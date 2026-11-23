<?php

namespace App\Http\Controllers;

use App\Services\MidtransNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MidtransNotificationController extends Controller
{
    public function __invoke(Request $request, MidtransNotificationService $service): JsonResponse
    {
        $payload = $request->json()->all();

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_status'] as $key) {
            if (! isset($payload[$key]) || $payload[$key] === '') {
                return response()->json(['message' => 'Payload notifikasi tidak lengkap.'], 400);
            }
        }

        $serverKey = (string) config('services.midtrans.server_key');

        if ($serverKey === '') {
            Log::error('Server key Midtrans belum dikonfigurasi.');

            return response()->json(['message' => 'Konfigurasi pembayaran tidak tersedia.'], 500);
        }

        $expected = hash(
            'sha512',
            (string) $payload['order_id']
                .(string) $payload['status_code']
                .(string) $payload['gross_amount']
                .$serverKey
        );

        if (! hash_equals($expected, (string) $payload['signature_key'])) {
            Log::warning('Signature notifikasi Midtrans tidak valid.', [
                'midtrans_order_id' => (string) $payload['order_id'],
            ]);

            return response()->json(['message' => 'Signature tidak valid.'], 403);
        }

        $result = $service->handle($payload);

        return response()->json(['message' => $result['message']], $result['status']);
    }
}
