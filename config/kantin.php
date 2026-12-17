<?php

return [
    // Batas subtotal menu (tanpa biaya admin) yang masih boleh dibayar dengan COD.
    'cod_max_amount' => (int) env('COD_MAX_AMOUNT', 20000),
    'admin_fee' => (int) env('ADMIN_FEE', 1000),
    // Batas waktu pembayaran online (menit) sebelum transaksi Midtrans kedaluwarsa.
    'payment_expiry_minutes' => (int) env('PAYMENT_EXPIRY_MINUTES', 30),
    // Jeda minimal antar pemeriksaan status Midtrans per pesanan (detik).
    'payment_status_sync_cooldown' => (int) env('PAYMENT_STATUS_SYNC_COOLDOWN', 5),
    // Batas jumlah pesanan online yang masih menunggu pembayaran per pengguna.
    'max_pending_orders' => (int) env('MAX_PENDING_ORDERS', 3),
];
