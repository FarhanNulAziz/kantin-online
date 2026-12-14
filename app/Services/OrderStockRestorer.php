<?php

namespace App\Services;

use App\Models\Menu;
use App\Models\Order;

/**
 * Mengembalikan stok menu sesuai item pesanan.
 *
 * Dipakai oleh pembatalan otomatis (PaymentStatusUpdater) dan pembatalan
 * manual oleh admin. Pemanggil wajib memegang lockForUpdate pada baris order
 * dan memastikan transisi ke dibatalkan hanya terjadi sekali, sehingga stok
 * tidak pernah dikembalikan ganda.
 */
class OrderStockRestorer
{
    public function restore(Order $order): void
    {
        $order->loadMissing('items');

        foreach ($order->items as $item) {
            Menu::query()
                ->whereKey($item->menu_id)
                ->increment('stok', (int) $item->qty);
        }
    }
}
