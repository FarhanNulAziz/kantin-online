<?php

namespace App\Services;

use App\Enums\MidtransTransactionStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MidtransNotificationService
{
    /**
     * Proses notifikasi Midtrans yang signature-nya sudah diverifikasi.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: int, message: string}
     */
    public function handle(array $payload): array
    {
        $midtransOrderId = (string) $payload['order_id'];

        $payment = Payment::query()
            ->where('midtrans_order_id', $midtransOrderId)
            ->first();

        if (! $payment) {
            Log::warning('Notifikasi Midtrans untuk order_id yang tidak dikenal.', [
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

            $grossAmount = $this->normalizeAmount($payload['gross_amount'] ?? null);
            $orderTotal = (int) $lockedOrder->total_harga;
            $paymentAmount = $lockedPayment->jumlah === null ? null : (int) $lockedPayment->jumlah;

            if ($grossAmount === null
                || $grossAmount !== $orderTotal
                || ($paymentAmount !== null && $paymentAmount !== $grossAmount)) {
                Log::warning('Nominal notifikasi Midtrans tidak cocok dengan data pesanan.', [
                    'midtrans_order_id' => $lockedPayment->midtrans_order_id,
                    'order_id' => $lockedOrder->id,
                    'gross_amount' => $payload['gross_amount'] ?? null,
                    'total_harga' => $orderTotal,
                ]);

                return ['status' => 422, 'message' => 'Nominal tidak sesuai.'];
            }

            return $this->applyStatus($lockedOrder, $lockedPayment, $payload);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, message: string}
     */
    private function applyStatus(Order $order, Payment $payment, array $payload): array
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
            return $this->applyPaid($order, $payment, $metadata);
        }

        if ($target === 'pending') {
            return $this->applyPending($order, $payment, $metadata);
        }

        return $this->applyFailed($order, $payment, $metadata, $target);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: int, message: string}
     */
    private function applyPaid(Order $order, Payment $payment, array $metadata): array
    {
        if ($order->payment_status === 'paid') {
            $payment->update($metadata);

            return ['status' => 200, 'message' => 'Pembayaran sudah tercatat lunas.'];
        }

        if ($order->order_status === 'dibatalkan') {
            $payment->update($metadata);

            Log::warning('Pembayaran lunas diterima untuk pesanan yang sudah dibatalkan; perlu penanganan manual.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
            ]);

            return ['status' => 200, 'message' => 'Pesanan sudah dibatalkan; pembayaran perlu ditangani manual.'];
        }

        $payment->update($metadata);
        $order->update(['payment_status' => 'paid']);

        return ['status' => 200, 'message' => 'Pembayaran lunas.'];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: int, message: string}
     */
    private function applyPending(Order $order, Payment $payment, array $metadata): array
    {
        if ($order->order_status === 'dibatalkan' || $order->payment_status !== 'pending') {
            Log::info('Notifikasi pending diabaikan karena pesanan tidak lagi menunggu pembayaran.', [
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
    private function applyFailed(Order $order, Payment $payment, array $metadata, string $target): array
    {
        if ($order->payment_status === 'paid') {
            Log::warning('Notifikasi gagal/kedaluwarsa diabaikan karena pesanan sudah lunas.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'transaction_status' => $metadata['transaction_status'],
            ]);

            return ['status' => 200, 'message' => 'Pesanan sudah lunas; status tidak diturunkan.'];
        }

        if (in_array($order->payment_status, ['failed', 'expired'], true)) {
            return ['status' => 200, 'message' => 'Status akhir sudah tercatat.'];
        }

        if ($order->payment_status !== 'pending') {
            Log::info('Notifikasi gagal/kedaluwarsa diabaikan untuk status pembayaran saat ini.', [
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_id' => $order->id,
                'payment_status' => $order->payment_status,
            ]);

            return ['status' => 200, 'message' => 'Status pembayaran tidak berubah.'];
        }

        if ($order->order_status === 'dibatalkan') {
            // Pesanan sudah dibatalkan lewat jalur lain; stok dianggap sudah
            // dikembalikan sehingga notifikasi ini tidak boleh menambah stok lagi.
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
