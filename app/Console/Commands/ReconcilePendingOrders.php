<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\PaymentStatusSynchronizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcilePendingOrders extends Command
{
    /**
     * Toleransi tambahan sebelum order dianggap benar-benar melewati batas.
     */
    private const GRACE_MINUTES = 1;

    protected $signature = 'orders:reconcile-pending
                            {--limit=50 : Jumlah maksimum pesanan yang diproses per putaran}';

    protected $description = 'Rekonsiliasi pesanan online pending yang melewati batas waktu pembayaran dengan Midtrans';

    public function handle(PaymentStatusSynchronizer $synchronizer): int
    {
        $expiryMinutes = (int) config('kantin.payment_expiry_minutes', 30);

        if ($expiryMinutes <= 0) {
            $this->info('Batas waktu pembayaran tidak aktif; tidak ada pesanan yang direkonsiliasi.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $cutoff = now()->subMinutes($expiryMinutes + self::GRACE_MINUTES);

        $orders = Order::query()
            ->where('payment_method', 'online')
            ->where('payment_status', 'pending')
            ->where('order_status', '!=', 'dibatalkan')
            ->whereNotNull('created_at')
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($orders->isEmpty()) {
            $this->info('Tidak ada pesanan pending yang melewati batas waktu.');

            return self::SUCCESS;
        }

        $processed = 0;
        $cancelled = 0;
        $paid = 0;
        $pending = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($orders as $order) {
            $processed++;

            try {
                $outcome = $synchronizer->reconcile($order);
            } catch (Throwable $e) {
                $errors++;

                Log::error('Rekonsiliasi pesanan gagal; pesanan akan dicoba lagi pada putaran berikutnya.', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);

                $this->warn('Gagal memproses pesanan #'.$order->id.'.');

                continue;
            }

            switch ($outcome) {
                case PaymentStatusSynchronizer::OUTCOME_CANCELLED:
                    $cancelled++;
                    break;
                case PaymentStatusSynchronizer::OUTCOME_PAID:
                    $paid++;
                    break;
                case PaymentStatusSynchronizer::OUTCOME_PENDING:
                    $pending++;
                    break;
                case PaymentStatusSynchronizer::OUTCOME_ERROR:
                    $errors++;
                    break;
                default:
                    $skipped++;
                    break;
            }
        }

        $this->info(sprintf(
            'Rekonsiliasi selesai. Diproses: %d, Dibatalkan: %d, Dibayar: %d, Masih menunggu: %d, Dilewati: %d, Gagal: %d.',
            $processed,
            $cancelled,
            $paid,
            $pending,
            $skipped,
            $errors
        ));

        return self::SUCCESS;
    }
}
