<?php

namespace App\Services;

/**
 * @deprecated Logika notifikasi sudah dipindahkan ke PaymentStatusUpdater agar
 *             webhook dan sinkronisasi Get Status memakai jalur yang sama.
 *
 * Wrapper tipis ini dipertahankan agar pemanggil lama tetap kompatibel.
 */
class MidtransNotificationService
{
    public function __construct(private readonly PaymentStatusUpdater $updater) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, message: string}
     */
    public function handle(array $payload): array
    {
        return $this->updater->apply($payload);
    }
}
