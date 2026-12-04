<?php

namespace App\Enums;

/**
 * Pemetaan tunggal status transaksi Midtrans ke status pembayaran internal.
 *
 * Sumber data tepercaya hanya notifikasi server-to-server dengan signature
 * valid dan Get Status API yang dipanggil server-ke-server, sehingga seluruh
 * aturan pemetaan sengaja dipusatkan di sini.
 */
final class MidtransTransactionStatus
{
    public const SETTLEMENT = 'settlement';

    public const CAPTURE = 'capture';

    public const PENDING = 'pending';

    public const DENY = 'deny';

    public const FAILURE = 'failure';

    public const CANCEL = 'cancel';

    public const EXPIRE = 'expire';

    /**
     * Nilai yang diharapkan untuk kolom orders.payment_status.
     *
     * Null berarti status tidak dikenali dan tidak boleh mengubah apa pun.
     */
    public static function paymentStatus(?string $transactionStatus, ?string $fraudStatus): ?string
    {
        return match ($transactionStatus) {
            self::SETTLEMENT => 'paid',
            self::CAPTURE => $fraudStatus === 'accept' ? 'paid' : 'pending',
            self::PENDING => 'pending',
            self::DENY, self::FAILURE, self::CANCEL => 'failed',
            self::EXPIRE => 'expired',
            default => null,
        };
    }
}
