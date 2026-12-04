<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Payment;
use App\Services\MidtransService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PaymentController extends Controller
{
    public function pay(Request $request, Order $order, MidtransService $midtrans): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($order->payment_method !== 'online') {
            return response()->json(['message' => 'Pesanan COD tidak dapat dibayar melalui Midtrans.'], 422);
        }

        if ($order->order_status === 'dibatalkan') {
            return response()->json(['message' => 'Pesanan yang dibatalkan tidak dapat dibayar.'], 422);
        }

        return DB::transaction(function () use ($order, $midtrans): JsonResponse {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->payment_status !== 'pending') {
                return response()->json(['message' => 'Pesanan ini tidak dalam status menunggu pembayaran.'], 422);
            }

            $pendingPayment = $lockedOrder->payments()
                ->whereNotNull('snap_token')
                ->where(function ($q) {
                    $q->whereNull('transaction_status')
                        ->orWhere('transaction_status', 'pending');
                })
                ->latest()
                ->first();

            if ($pendingPayment) {
                return response()->json(['token' => $pendingPayment->snap_token]);
            }

            try {
                $result = $midtrans->createSnapToken($lockedOrder);

                Payment::create([
                    'order_id' => $lockedOrder->id,
                    'midtrans_order_id' => $result['order_id'],
                    'transaction_status' => 'pending',
                    'snap_token' => $result['token'],
                    'jumlah' => $lockedOrder->total_harga,
                ]);

                return response()->json(['token' => $result['token']]);
            } catch (Throwable $e) {
                Log::error('Gagal membuat Snap token Midtrans.', [
                    'order_id' => $lockedOrder->id,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'message' => 'Gagal memproses pembayaran. Silakan coba lagi.',
                ], 500);
            }
        });
    }

    /**
     * Ganti metode pembayaran Midtrans: expire transaksi lama, lalu buat token baru.
     *
     * Status pembayaran tetap hanya berubah lewat webhook yang signature-nya valid.
     * Penandaan "digantikan" adalah penanda internal server, bukan perubahan status.
     */
    public function changeMethod(Request $request, Order $order, MidtransService $midtrans): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            abort(403);
        }

        $preparation = DB::transaction(function () use ($order): array {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->payment_method !== 'online') {
                return [
                    'error' => [
                        'status' => 422,
                        'message' => 'Pesanan COD tidak dapat mengganti metode pembayaran Midtrans.',
                    ],
                ];
            }

            if ($lockedOrder->payment_status !== 'pending') {
                return [
                    'error' => [
                        'status' => 422,
                        'message' => 'Pesanan ini tidak dalam status menunggu pembayaran.',
                    ],
                ];
            }

            if ($lockedOrder->order_status === 'dibatalkan') {
                return [
                    'error' => [
                        'status' => 422,
                        'message' => 'Pesanan yang dibatalkan tidak dapat mengganti metode pembayaran.',
                    ],
                ];
            }

            $latestPayment = $lockedOrder->payments()->latest('id')->first();

            if (! $latestPayment || $latestPayment->payment_type === null) {
                // Pembeli belum memilih metode, jadi belum ada transaksi Midtrans
                // yang perlu di-expire. Token lama boleh dipakai ulang bila masih valid.
                return [
                    'action' => 'reuse',
                    'token' => $latestPayment?->snap_token,
                    'window_open' => $this->paymentWindowIsOpen($lockedOrder),
                ];
            }

            $latestPayment->forceFill(['digantikan_pada' => now()])->save();

            // Commit penanda digantikan_pada sebelum memanggil Midtrans agar webhook
            // yang datang bersamaan sudah melihat payment lama sebagai tergantikan.
            return [
                'action' => 'expire',
                'payment_id' => $latestPayment->id,
                'midtrans_order_id' => (string) $latestPayment->midtrans_order_id,
            ];
        });

        if (isset($preparation['error'])) {
            return response()->json(
                ['message' => $preparation['error']['message']],
                $preparation['error']['status']
            );
        }

        if ($preparation['action'] === 'reuse') {
            if (! empty($preparation['token']) && $preparation['window_open']) {
                return response()->json(['token' => $preparation['token']]);
            }

            return $this->createNewPayment($order, $midtrans);
        }

        $expire = $midtrans->expireTransaction($preparation['midtrans_order_id']);

        if ($expire['status'] === MidtransService::EXPIRE_FINAL) {
            $this->clearReplacementMark((int) $preparation['payment_id']);

            Log::warning('Penggantian metode pembayaran dibatalkan karena transaksi Midtrans sudah final.', [
                'order_id' => $order->id,
                'payment_id' => $preparation['payment_id'],
            ]);

            return response()->json(['message' => 'Pembayaran sudah diterima/sedang diproses'], 409);
        }

        if ($expire['status'] === MidtransService::EXPIRE_ERROR) {
            $this->clearReplacementMark((int) $preparation['payment_id']);

            Log::error('Gagal mengganti metode pembayaran karena error Midtrans.', [
                'order_id' => $order->id,
                'payment_id' => $preparation['payment_id'],
            ]);

            return response()->json(['message' => $expire['message']], 502);
        }

        // EXPIRE_SUCCESS dan EXPIRE_NOT_FOUND sama-sama boleh lanjut membuat token baru.
        return $this->createNewPayment($order, $midtrans);
    }

    private function createNewPayment(Order $order, MidtransService $midtrans): JsonResponse
    {
        try {
            $result = $midtrans->createSnapToken($order);

            Payment::create([
                'order_id' => $order->id,
                'midtrans_order_id' => $result['order_id'],
                'transaction_status' => 'pending',
                'snap_token' => $result['token'],
                'jumlah' => $order->total_harga,
            ]);

            return response()->json(['token' => $result['token']]);
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getMessage() === MidtransService::EXPIRED_WINDOW_MESSAGE) {
                return response()->json(['message' => MidtransService::EXPIRED_WINDOW_MESSAGE], 422);
            }

            Log::error('Gagal membuat Snap token saat mengganti metode pembayaran.', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal memproses pembayaran. Silakan coba lagi.',
            ], 500);
        }
    }

    private function clearReplacementMark(int $paymentId): void
    {
        Payment::query()
            ->whereKey($paymentId)
            ->update(['digantikan_pada' => null]);
    }

    private function paymentWindowIsOpen(Order $order): bool
    {
        $expiryMinutes = (int) config('kantin.payment_expiry_minutes', 30);

        if ($expiryMinutes <= 0) {
            return true;
        }

        if (! $order->created_at) {
            return true;
        }

        return $order->created_at->copy()->addMinutes($expiryMinutes)->isFuture();
    }
}
