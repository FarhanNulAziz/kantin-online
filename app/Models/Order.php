<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'order_type',
    'payment_method',
    'subtotal',
    'biaya_admin',
    'total_harga',
    'payment_status',
    'order_status',
])]
class Order extends Model
{
    public const PAYMENT_STATUS_LABELS = [
        'pending' => 'Menunggu Pembayaran',
        'paid' => 'Lunas',
        'failed' => 'Gagal',
        'expired' => 'Kedaluwarsa',
        'cod_pending' => 'Bayar di Kasir',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'biaya_admin' => 'integer',
            'total_harga' => 'integer',
        ];
    }

    public function paymentStatusLabel(): string
    {
        return self::PAYMENT_STATUS_LABELS[$this->payment_status]
            ?? ucfirst((string) $this->payment_status);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
