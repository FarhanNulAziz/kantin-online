<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mengatur transisi order_status oleh admin.
 *
 * Semua mutasi berjalan di dalam transaksi dengan lockForUpdate pada baris
 * order. Status saat ini selalu divalidasi ulang di dalam lock agar klik
 * ganda atau request bersamaan tidak dapat melompati langkah atau
 * mengembalikan stok dua kali.
 */
class OrderStatusManager
{
    /**
     * Urutan maju satu arah. Status yang tidak ada di sini bersifat final.
     */
    private const NEXT_STATUS = [
        'baru' => 'diproses',
        'diproses' => 'siap_diambil',
        'siap_diambil' => 'selesai',
    ];

    public function __construct(private readonly OrderStockRestorer $stockRestorer) {}

    /**
     * Pindahkan pesanan ke status tujuan yang harus tepat satu langkah di depan.
     */
    public function advance(Order $order, string $targetStatus): Order
    {
        return DB::transaction(function () use ($order, $targetStatus): Order {
            $lockedOrder = $this->lock($order);

            $nextStatus = $this->nextStatus($lockedOrder);

            if ($nextStatus === null) {
                $this->fail('Status pesanan sudah final dan tidak dapat diubah.');
            }

            if ($targetStatus !== $nextStatus) {
                $this->fail(
                    'Transisi status tidak sah. Langkah berikutnya adalah '
                    .(Order::ORDER_STATUS_LABELS[$nextStatus] ?? ucfirst($nextStatus)).'.'
                );
            }

            $blocker = $this->advanceBlocker($lockedOrder, $targetStatus);

            if ($blocker !== null) {
                $this->fail($blocker);
            }

            $lockedOrder->update(['order_status' => $targetStatus]);

            return $lockedOrder;
        });
    }

    /**
     * Batalkan pesanan dan kembalikan stok tepat satu kali.
     */
    public function cancel(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $lockedOrder = $this->lock($order);

            if (! in_array($lockedOrder->order_status, ['baru', 'diproses'], true)) {
                $this->fail('Pesanan hanya dapat dibatalkan saat berstatus Baru atau Diproses.');
            }

            if ($lockedOrder->payment_status === 'paid') {
                $this->fail('Pesanan sudah lunas. Pembatalan memerlukan refund manual di luar sistem.');
            }

            if (! in_array($lockedOrder->payment_status, ['pending', 'cod_pending'], true)) {
                $this->fail('Status pembayaran pesanan ini sudah final sehingga tidak dapat dibatalkan.');
            }

            // Pengembalian stok dilakukan di dalam lock dan hanya setelah
            // status saat ini dipastikan bukan dibatalkan. Transisi ke
            // dibatalkan di bawah membuat pemanggilan kedua selalu ditolak.
            $this->stockRestorer->restore($lockedOrder);

            $lockedOrder->update(['order_status' => 'dibatalkan']);

            return $lockedOrder;
        });
    }

    /**
     * Konfirmasi pembayaran COD. Idempotent bila sudah lunas.
     */
    public function confirmCodPayment(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $lockedOrder = $this->lock($order);

            if ($lockedOrder->payment_method !== 'cod') {
                $this->fail('Konfirmasi pembayaran hanya berlaku untuk pesanan COD.');
            }

            if ($lockedOrder->order_status === 'dibatalkan') {
                $this->fail('Pesanan yang sudah dibatalkan tidak dapat dikonfirmasi lunas.');
            }

            if ($lockedOrder->payment_status === 'paid') {
                return $lockedOrder;
            }

            if ($lockedOrder->payment_status !== 'cod_pending') {
                $this->fail('Pesanan ini tidak sedang menunggu pembayaran COD.');
            }

            $lockedOrder->update(['payment_status' => 'paid']);

            return $lockedOrder;
        });
    }

    public function nextStatus(Order $order): ?string
    {
        return self::NEXT_STATUS[$order->order_status] ?? null;
    }

    public function canAdvance(Order $order): bool
    {
        $nextStatus = $this->nextStatus($order);

        return $nextStatus !== null && $this->advanceBlocker($order, $nextStatus) === null;
    }

    public function canCancel(Order $order): bool
    {
        return in_array($order->order_status, ['baru', 'diproses'], true)
            && in_array($order->payment_status, ['pending', 'cod_pending'], true);
    }

    public function canConfirmCod(Order $order): bool
    {
        return $order->payment_method === 'cod'
            && $order->order_status !== 'dibatalkan'
            && $order->payment_status === 'cod_pending';
    }

    /**
     * Alasan pesanan tidak boleh maju ke status tujuan, atau null bila boleh.
     */
    private function advanceBlocker(Order $order, string $targetStatus): ?string
    {
        if ($targetStatus === 'selesai') {
            if ($order->payment_status !== 'paid') {
                return $order->payment_method === 'cod'
                    ? 'Konfirmasi pembayaran COD terlebih dahulu sebelum menyelesaikan pesanan.'
                    : 'Pesanan online belum lunas sehingga tidak dapat diselesaikan.';
            }

            return null;
        }

        if ($order->payment_method === 'online' && $order->payment_status !== 'paid') {
            return 'Pesanan online belum lunas sehingga belum dapat diproses.';
        }

        if ($order->payment_method === 'cod'
            && ! in_array($order->payment_status, ['cod_pending', 'paid'], true)) {
            return 'Status pembayaran COD tidak valid untuk memproses pesanan.';
        }

        return null;
    }

    private function lock(Order $order): Order
    {
        return Order::query()
            ->whereKey($order->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['status' => $message]);
    }
}
