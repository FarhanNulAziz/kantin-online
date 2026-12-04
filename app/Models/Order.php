<?php

namespace App\Models;

use Carbon\CarbonInterface;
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

    /**
     * Batas waktu pembayaran online. Null berarti batas waktu tidak aktif.
     */
    public function paymentDeadline(): ?CarbonInterface
    {
        $minutes = (int) config('kantin.payment_expiry_minutes', 30);

        if ($minutes <= 0 || $this->created_at === null) {
            return null;
        }

        return $this->created_at->copy()->addMinutes($minutes);
    }

    /**
     * Apakah jendela pembayaran sudah lewat (dengan toleransi opsional).
     */
    public function paymentWindowClosed(int $graceMinutes = 0): bool
    {
        $deadline = $this->paymentDeadline();

        return $deadline !== null
            && $deadline->copy()->addMinutes($graceMinutes)->isPast();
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
