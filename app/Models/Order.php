<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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

    public const ORDER_STATUS_LABELS = [
        'baru' => 'Baru',
        'diproses' => 'Diproses',
        'siap_diambil' => 'Siap Diambil',
        'selesai' => 'Selesai',
        'dibatalkan' => 'Dibatalkan',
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

    public function orderStatusLabel(): string
    {
        return self::ORDER_STATUS_LABELS[$this->order_status]
            ?? ucfirst((string) $this->order_status);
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

    /**
     * Pesanan yang masih berjalan dan layak masuk antrean admin.
     *
     * Pesanan online hanya masuk setelah lunas; COD tetap masuk meskipun
     * pembayarannya belum dikonfirmasi.
     */
    public function scopeActiveQueue(Builder $query): Builder
    {
        return $query
            ->whereIn('order_status', ['baru', 'diproses', 'siap_diambil'])
            ->where(function (Builder $query) {
                $query->where('payment_method', 'cod')
                    ->orWhere('payment_status', 'paid');
            });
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
