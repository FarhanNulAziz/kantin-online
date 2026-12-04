<?php

namespace App\Services;

use App\Enums\MidtransTransactionStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Satu-satunya tempat penerapan status transaksi Midtrans ke payment/order.
 *
 * Dipakai oleh webhook (setelah signature diverifikasi) dan oleh sinkronisasi
 * Get Status API, sehingga pemetaan status, validasi nominal, idempotensi,
 * pengembalian stok, dan perlindungan payment yang digantikan selalu identik.
 */
class PaymentStatusUpdater
{
    /**
     * Terapkan status transaksi Midtrans ke payment/order terkait.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: int, message: string}
     */
    public function apply(array $payload): array
    {
        $midtransOrderId = (string) $payload['order_id'];

        $payment = Payment::query()
            ->where('midtrans_order_id', $midtransOrderId)
            ->first();

        if (! $payment) {
            Log::warning('Status Midtrans untuk order_id yang tidak dikenal.', [
                'midtrans_order_id' => $midtransOrderId,
            ]);

            return ['status' => 404, 'message' => 'Pesanan tidak ditemukan.'];
        }

        return DB::transaction(function () use ($payment, $payload): array {
            $lockedPayment = Payment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedOrder = Order::query()
                ->whereKey($lockedPayment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $latestPaymentId = (int) Payment::query()
                ->where('order_id', $lockedOrder->id)
                ->max('id');

            // Status untuk payment yang sudah ditandai digantikan (atau bukan
            // payment terbaru) tidak boleh lagi mengubah status pesanan/stok.
            $isSuperseded = $lockedPayment->digantikan_pada !== null
                || (int) $lockedPayment->id !== $latestPaymentId;

            $grossAmount = $this->normalizeAmount($payload['gross_amount'] ?? null);
            $orderTotal = (int) $lockedOrder->total_harga;
            $paymentAmount = $lockedPayment->jumlah === null ? null : (int) $lockedPayment->jumlah;

            if ($grossAmount === null
                || $grossAmount !== $orderTotal
                || ($paymentAmount !== null && $paymentAmount !== $grossAmount)) {
                Log::warning('Nominal status Midtrans tidak cocok dengan data pesanan.', [
                    'midtrans_order_id' => $lockedPayment->midtrans_order_id,
                    'order_id' => $lockedOrder->id,
                    'gross_amount' => $payload['gross_amount'] ?? null,
                    'total_harga' => $orderTotal,
                ]);

                return ['status' => 422, 'message' => 'Nominal tidak sesuai.'];
            }

            return $this->applyStatus($lockedOrder, $lockedPayment, $payload, $isSuperseded);
        });
    }

    /**
     * Batalkan order pending yang belum pernah memiliki payment Midtrans.
     *
     * Dipakai saat batas waktu pembayaran lewat sebelum pembeli sempat memilih
     * metode. Stok hanya dikembalikan sekali dan order yang sudah lunas tidak
     * pernah diturunkan.
     *
     * @return array{status: int, message: string}
     */
    public function expireWithoutPayment(Order $order): array
    {
        return DB::transaction(function () use ($order): array {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payments()->exists()) {
                return ['status' => 409, 'message' => 'Pesanan sudah memiliki data pembayaran.'];
            }

            if ($lockedOrder->payment_status === 'paid') {
                return ['status' => 200, 'message' => 'Pesanan sudah lunas; status tidak diturunkan.'];
            }

            if (in_array($lockedOrder->payment_status, ['failed', 'expired'], true)) {
                return ['status' => 200, 'message' => 'Status akhir sudah tercatat.'];
            }

            if ($lockedOrder->payment_status !== 'pending') {
                return ['status' => 200, 'message' => 'Status pembayaran tidak berubah.'];
            }

            if ($lockedOrder->order_status === 'dibatalkan') {
                $lockedOrder->update(['payment_status' => 'expired']);

                return ['status' => 200, 'message' => 'Pesanan sudah dibatalkan.'];
            }

            $this->restoreStock($lockedOrder);

            $lockedOrder->update([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
            ]);

            return ['status' => 200, 'message' => 'Pesanan dibatalkan karena batas waktu pembayaran habis.'];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, message: string}
     */
    private function applyStatus(Order $order, Payment $payment, array $payload, bool $isSuperseded): array
    {
        $transactionStatus = (string) $payload['transaction_status'];
        $fraudStatus = isset($payload['fraud_status']) ? (string) $payload['fraud_status'] : null;
        $target = MidtransTransactionStatus::paymentStatus($transactionStatus, $fraudStatus);

        $metadata = [
            'transaction_status' => $transactionStatus,
            'transaction_id' => isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null,
            'payment_type' => isset($payload['payment_type']) ? (string) $payload['payment_type'] : null,
            'fraud_status' => $fraudStatus,
        ];

        if ($target === null) {
            $payment->update($metadata);

            Log::info('Status transaksi Midtrans tidak dikenali dan diabaikan.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'transaction_status' => $transactionStatus,
            ]);

            return ['status' => 200, 'message' => 'Status transaksi diabaikan.'];
        }

        if ($target === 'paid') {
            return $this->applyPaid($order, $payment, $metadata, $isSuperseded);
        }

        if ($target === 'pending') {
            return $this->applyPending($order, $payment, $metadata, $isSuperseded);
        }

        return $this->applyFailed($order, $payment, $metadata, $target, $isSuperseded);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: int, message: string}
     */
    private function applyPaid(Order $order, Payment $payment, array $metadata, bool $isSuperseded): array
    {
        // Status settlement/capture yang sama bisa diterapkan berulang.
        $alreadySettled = in_array((string) $payment->transaction_status, ['settlement', 'capture'], true);

        if ($order->payment_status === 'paid') {
            $payment->update($metadata);

            if (! $alreadySettled) {
                Log::warning('Pembayaran lunas dari transaksi lain; kemungkinan pembayaran ganda, perlu refund manual.', [
                    'midtrans_order_id' => $payment->midtrans_order_id,
                    'order_id' => $order->id,
                ]);
            }

            return ['status' => 200, 'message' => 'Pembayaran sudah tercatat lunas.'];
        }

        if ($order->order_status === 'dibatalkan') {
            Log::warning('Pembayaran lunas diterima untuk pesanan yang sudah dibatalkan; pesanan ditandai lunas dan perlu penanganan manual.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
            ]);
        }

        $payment->update($metadata);
        $order->update(['payment_status' => 'paid']);

        if ($isSuperseded) {
            Log::warning('Pembayaran lunas diterima dari transaksi yang sudah digantikan; pesanan ditandai lunas tanpa mengubah stok.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
            ]);
        }

        return ['status' => 200, 'message' => 'Pembayaran lunas.'];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: int, message: string}
     */
    private function applyPending(Order $order, Payment $payment, array $metadata, bool $isSuperseded): array
    {
        if ($isSuperseded) {
            $payment->update($metadata);

            Log::info('Status pending untuk pembayaran yang sudah digantikan; status pesanan tidak diubah.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
            ]);

            return ['status' => 200, 'message' => 'Pembayaran sudah digantikan; status pesanan tidak diubah.'];
        }

        if ($order->order_status === 'dibatalkan' || $order->payment_status !== 'pending') {
            Log::info('Status pending diabaikan karena pesanan tidak lagi menunggu pembayaran.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'payment_status' => $order->payment_status,
            ]);

            return ['status' => 200, 'message' => 'Status pending diabaikan.'];
        }

        $payment->update($metadata);

        return ['status' => 200, 'message' => 'Pembayaran masih menunggu.'];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: int, message: string}
     */
    private function applyFailed(Order $order, Payment $payment, array $metadata, string $target, bool $isSuperseded): array
    {
        if ($isSuperseded) {
            // Hanya catatan payment lama yang diperbarui: pesanan tidak dibatalkan
            // dan stok tidak dikembalikan karena pembeli masih punya transaksi baru.
            $payment->update($metadata);

            Log::info('Status gagal/kedaluwarsa untuk pembayaran yang sudah digantikan; pesanan dan stok tidak diubah.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'transaction_status' => $metadata['transaction_status'],
            ]);

            return ['status' => 200, 'message' => 'Pembayaran sudah digantikan; status pesanan tidak diubah.'];
        }

        if ($order->payment_status === 'paid') {
            Log::warning('Status gagal/kedaluwarsa diabaikan karena pesanan sudah lunas.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'transaction_status' => $metadata['transaction_status'],
            ]);

            return ['status' => 200, 'message' => 'Pesanan sudah lunas; status tidak diturunkan.'];
        }

        // Pesanan bisa saja masih pending padahal salah satu payment-nya sudah
        // settlement/capture-accept (mis. webhook lain belum sempat diterapkan).
        // Status gagal/kedaluwarsa tidak boleh membatalkan pesanan seperti itu.
        $hasSettledPayment = Payment::query()
            ->where('order_id', $order->id)
            ->where(function ($query) {
                $query->where('transaction_status', 'settlement')
                    ->orWhere(function ($query) {
                        $query->where('transaction_status', 'capture')
                            ->where('fraud_status', 'accept');
                    });
            })
            ->exists();

        if ($hasSettledPayment) {
            Log::warning('Status gagal/kedaluwarsa diabaikan karena pesanan memiliki pembayaran lunas.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'transaction_status' => $metadata['transaction_status'],
            ]);

            return ['status' => 200, 'message' => 'Pesanan memiliki pembayaran lunas; status tidak diturunkan.'];
        }

        if (in_array($order->payment_status, ['failed', 'expired'], true)) {
            return ['status' => 200, 'message' => 'Status akhir sudah tercatat.'];
        }

        if ($order->payment_status !== 'pending') {
            Log::info('Status gagal/kedaluwarsa diabaikan untuk status pembayaran saat ini.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'payment_status' => $order->payment_status,
            ]);

            return ['status' => 200, 'message' => 'Status pembayaran tidak berubah.'];
        }

        if ($order->order_status === 'dibatalkan') {
            // Pesanan sudah dibatalkan lewat jalur lain; stok dianggap sudah
            // dikembalikan sehingga status ini tidak boleh menambah stok lagi.
            $payment->update($metadata);
            $order->update(['payment_status' => $target]);

            Log::info('Stok tidak dikembalikan karena pesanan sudah dibatalkan.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
            ]);

            return ['status' => 200, 'message' => 'Pesanan sudah dibatalkan.'];
        }

        $this->restoreStock($order);

        $payment->update($metadata);
        $order->update([
            'payment_status' => $target,
            'order_status' => 'dibatalkan',
        ]);

        return ['status' => 200, 'message' => 'Pesanan dibatalkan.'];
    }

    /**
     * Kembalikan stok menu sesuai order_items. Hanya dipanggil saat transisi
     * pending -> failed/expired di dalam lock, sehingga tidak pernah ganda.
     */
    private function restoreStock(Order $order): void
    {
        $order->loadMissing('items');

        foreach ($order->items as $item) {
            Menu::query()
                ->whereKey($item->menu_id)
                ->increment('stok', (int) $item->qty);
        }
    }

    private function normalizeAmount(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return (int) round((float) $value);
    }
}
