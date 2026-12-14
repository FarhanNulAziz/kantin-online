<?php

namespace App\Services;

use App\Enums\MidtransTransactionStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sinkronisasi cadangan status pembayaran lewat Midtrans Get Status API.
 *
 * Hanya dipakai untuk pesanan yang masih menunggu pembayaran. Hasil API tidak
 * pernah langsung dipercaya: order_id dan nominal divalidasi terhadap data di
 * database sebelum status diterapkan lewat PaymentStatusUpdater yang sama
 * dengan webhook. Bila batas waktu sudah lewat dan Midtrans melaporkan
 * transaksi belum ada/masih pending, transaksi di-expire lalu pesanan
 * dibatalkan secara lokal melalui service yang sama.
 */
class PaymentStatusSynchronizer
{
    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_PENDING = 'pending';

    public const OUTCOME_PAID = 'paid';

    public const OUTCOME_CANCELLED = 'cancelled';

    public const OUTCOME_ERROR = 'error';

    public function __construct(
        private readonly MidtransService $midtrans,
        private readonly PaymentStatusUpdater $updater,
    ) {}

    /**
     * Dipakai orders.status: satu pemeriksaan per pesanan dalam jendela cooldown.
     */
    public function sync(Order $order): void
    {
        $this->reconcile($order, true);
    }

    /**
     * Rekonsiliasi satu pesanan dan kembalikan hasilnya untuk ringkasan command.
     */
    public function reconcile(Order $order, bool $respectCooldown = false): string
    {
        $order->refresh();

        if ($order->payment_status !== 'pending' || $order->order_status === 'dibatalkan') {
            return self::OUTCOME_SKIPPED;
        }

        $payment = $order->payments()->latest('id')->first();

        if ($payment === null) {
            return $this->cancelWithoutPayment($order);
        }

        // Jangan membanjiri Midtrans dari polling halaman: paling banyak satu
        // panggilan per pesanan dalam jendela cooldown. Cache::add bersifat
        // atomik pada store yang mendukungnya dan nilai kedaluwarsa sendiri.
        if ($respectCooldown) {
            $cooldown = max(1, (int) config('kantin.payment_status_sync_cooldown', 5));
            $lockKey = 'midtrans-status-check:'.$order->id;

            if (! Cache::add($lockKey, now()->getTimestamp(), $cooldown)) {
                return self::OUTCOME_SKIPPED;
            }
        }

        $resolvedFromSnap = false;

        $result = $this->midtrans->getTransactionStatus((string) $payment->midtrans_order_id);

        if ($result['status'] === MidtransService::STATUS_ERROR) {
            // error sudah dicatat oleh MidtransService tanpa Server Key.
            Log::warning('Sinkronisasi status Midtrans gagal; status pesanan tidak diubah.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
            ]);

            return self::OUTCOME_ERROR;
        }

        if ($result['status'] === MidtransService::STATUS_NOT_FOUND) {
            $snapAttempted = filled($payment->snap_token);
            $snapResult = $snapAttempted
                ? $this->midtrans->getSnapTransactionStatus((string) $payment->snap_token)
                : null;

            if ($snapResult !== null && $snapResult['status'] === MidtransService::STATUS_OK) {
                // Transaksi DANA (dan metode Snap lain) bisa ditemukan lewat
                // snap_token meski Get Status by order_id mengembalikan 404.
                $result = $snapResult;
                $resolvedFromSnap = true;
            } elseif ($snapAttempted && $this->paymentHasBeenObserved($payment)) {
                // Metode pernah teramati sebelumnya, jadi transaksi nyata mungkin
                // ada. Respons Snap yang belum valid tidak boleh membatalkan order.
                Log::warning('Sinkronisasi status Snap belum dapat dipastikan; pesanan tidak dibatalkan.', [
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                ]);

                return self::OUTCOME_ERROR;
            } elseif ($order->paymentWindowClosed()) {
                return $this->cancelPastDue($order, $payment);
            } else {
                return self::OUTCOME_PENDING;
            }
        }

        $payload = $result['payload'];
        $responseOrderId = isset($payload['order_id']) ? (string) $payload['order_id'] : '';

        if ($responseOrderId !== (string) $payment->midtrans_order_id) {
            Log::warning('order_id dari Midtrans Get Status tidak cocok dengan data pembayaran; sinkronisasi diabaikan.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'expected_midtrans_order_id' => $payment->midtrans_order_id,
                'response_midtrans_order_id' => $responseOrderId,
            ]);

            return self::OUTCOME_SKIPPED;
        }

        try {
            // Validasi gross_amount dan seluruh aturan status tetap dilakukan
            // oleh PaymentStatusUpdater, sama seperti jalur webhook.
            $applied = $this->updater->apply($payload);
        } catch (Throwable $e) {
            Log::error('Gagal menerapkan status Midtrans hasil sinkronisasi.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return self::OUTCOME_ERROR;
        }

        if (($applied['status'] ?? 500) >= 400) {
            Log::warning('Status Midtrans hasil sinkronisasi tidak diterapkan.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'status' => $applied['status'] ?? null,
            ]);

            return self::OUTCOME_ERROR;
        }

        $order->refresh();
        $payment->refresh();

        if ($order->payment_status === 'paid') {
            return self::OUTCOME_PAID;
        }

        if ($order->order_status === 'dibatalkan') {
            return self::OUTCOME_CANCELLED;
        }

        $transactionStatus = strtolower((string) ($payload['transaction_status'] ?? ''));

        if ($transactionStatus === MidtransTransactionStatus::PENDING && $order->paymentWindowClosed()) {
            if ($resolvedFromSnap) {
                // Snap sudah mengonfirmasi transaksi masih pending: tunggu
                // status final dari Snap, jangan expire/batalkan lokal.
                return self::OUTCOME_PENDING;
            }

            return $this->cancelPastDue($order, $payment);
        }

        if ($transactionStatus === MidtransTransactionStatus::PENDING) {
            return self::OUTCOME_PENDING;
        }

        // Status yang tidak dikenal atau sudah final tetapi tidak mengubah
        // pesanan (mis. pembayaran yang digantikan) bukan error.
        return self::OUTCOME_SKIPPED;
    }

    /**
     * Payment dianggap pernah teramati bila metode atau id transaksinya sudah
     * tersimpan dari respons Midtrans sebelumnya.
     */
    private function paymentHasBeenObserved(Payment $payment): bool
    {
        return $payment->payment_type !== null || $payment->transaction_id !== null;
    }

    /**
     * Expire transaksi di Midtrans lalu terapkan pembatalan lokal lewat
     * PaymentStatusUpdater. Error jaringan/API tidak pernah membatalkan order.
     */
    private function cancelPastDue(Order $order, Payment $payment): string
    {
        $expire = $this->midtrans->expireTransaction((string) $payment->midtrans_order_id);

        if ($expire['status'] === MidtransService::EXPIRE_ERROR) {
            Log::warning('Expire transaksi Midtrans gagal; pesanan tidak dibatalkan dan akan dicoba lagi.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
            ]);

            return self::OUTCOME_ERROR;
        }

        if ($expire['status'] === MidtransService::EXPIRE_FINAL) {
            Log::warning('Expire transaksi Midtrans ditolak karena transaksi sudah final; status pesanan tidak diubah.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
            ]);

            return self::OUTCOME_SKIPPED;
        }

        if ($expire['status'] === MidtransService::EXPIRE_NOT_FOUND && $payment->transaction_id !== null) {
            // Transaksi pernah teramati, jadi 404 tidak boleh dianggap aman
            // untuk dibatalkan. Coba lagi pada putaran berikutnya.
            Log::warning('Expire transaksi Midtrans tidak menemukan transaksi padahal transaction_id diketahui; pesanan tidak dibatalkan.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
            ]);

            return self::OUTCOME_ERROR;
        }

        // EXPIRE_SUCCESS dan EXPIRE_NOT_FOUND (tanpa transaction_id) boleh
        // dilanjutkan ke pembatalan lokal. Payload dibuat dari data tepercaya di
        // database dan tetap melewati seluruh guard PaymentStatusUpdater
        // (nominal, idempotensi, stok, pembayaran yang digantikan, dan paid).
        $amount = $payment->jumlah ?? $order->total_harga;

        $payload = [
            'order_id' => (string) $payment->midtrans_order_id,
            'status_code' => '407',
            'gross_amount' => number_format((float) $amount, 2, '.', ''),
            'transaction_status' => MidtransTransactionStatus::EXPIRE,
            'transaction_id' => $payment->transaction_id,
            'payment_type' => $payment->payment_type,
            'fraud_status' => $payment->fraud_status,
        ];

        try {
            $applied = $this->updater->apply($payload);
        } catch (Throwable $e) {
            Log::error('Gagal membatalkan pesanan setelah expire Midtrans.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return self::OUTCOME_ERROR;
        }

        if (($applied['status'] ?? 500) >= 400) {
            return self::OUTCOME_ERROR;
        }

        $order->refresh();

        if ($order->payment_status === 'paid') {
            return self::OUTCOME_PAID;
        }

        if ($order->order_status === 'dibatalkan') {
            return self::OUTCOME_CANCELLED;
        }

        return self::OUTCOME_SKIPPED;
    }

    /**
     * Order pending tanpa payment: tidak ada transaksi Midtrans untuk
     * diperiksa, jadi batas waktu diselesaikan dengan pembatalan lokal.
     */
    private function cancelWithoutPayment(Order $order): string
    {
        if (! $order->paymentWindowClosed()) {
            return self::OUTCOME_PENDING;
        }

        try {
            $applied = $this->updater->expireWithoutPayment($order);
        } catch (Throwable $e) {
            Log::error('Gagal membatalkan pesanan pending tanpa pembayaran.', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return self::OUTCOME_ERROR;
        }

        if (($applied['status'] ?? 500) >= 400) {
            return self::OUTCOME_ERROR;
        }

        $order->refresh();

        return $order->order_status === 'dibatalkan'
            ? self::OUTCOME_CANCELLED
            : self::OUTCOME_SKIPPED;
    }
}
