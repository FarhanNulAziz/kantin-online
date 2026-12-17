<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Config;
use Midtrans\Snap;
use Throwable;

class MidtransService
{
    public const EXPIRE_SUCCESS = 'success';

    public const EXPIRE_NOT_FOUND = 'not_found';

    public const EXPIRE_FINAL = 'final';

    public const EXPIRE_ERROR = 'error';

    public const EXPIRED_WINDOW_MESSAGE = 'Batas waktu pembayaran pesanan sudah habis.';

    public const STATUS_OK = 'ok';

    public const STATUS_NOT_FOUND = 'not_found';

    public const STATUS_ERROR = 'error';

    // Midtrans menetapkan durasi expiry minimal satu menit.
    public const MIN_EXPIRY_MINUTES = 1;

    private const SANDBOX_API_BASE = 'https://api.sandbox.midtrans.com';

    // Endpoint status Snap memakai host aplikasi, bukan api.sandbox. Hanya
    // sandbox yang didefinisikan karena aplikasi belum memakai mode produksi.
    private const SNAP_API_BASE = 'https://app.sandbox.midtrans.com';

    public function __construct()
    {
        Config::$serverKey = (string) config('services.midtrans.server_key');
        Config::$isProduction = false;
        Config::$isSanitized = true;
        Config::$is3ds = true;
    }

    /** @return array{token: string, order_id: string} */
    public function createSnapToken(Order $order): array
    {
        $params = $this->buildPayload($order);
        $token = Snap::getSnapToken($params);

        return [
            'token' => (string) $token,
            'order_id' => $params['transaction_details']['order_id'],
        ];
    }

    /**
     * Minta Midtrans meng-expire transaksi agar metode pembayaran bisa dipilih ulang.
     *
     * Tidak pernah mencatat Server Key ke log atau mengembalikannya ke pemanggil.
     *
     * @return array{status: string, message: string}
     */
    public function expireTransaction(string $midtransOrderId): array
    {
        $serverKey = (string) config('services.midtrans.server_key');

        if ($serverKey === '') {
            Log::error('Server key Midtrans belum dikonfigurasi saat mencoba expire transaksi.', [
                'midtrans_order_id' => $midtransOrderId,
            ]);

            return [
                'status' => self::EXPIRE_ERROR,
                'message' => 'Konfigurasi pembayaran tidak tersedia.',
            ];
        }

        try {
            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->timeout(10)
                ->post(self::SANDBOX_API_BASE.'/v2/'.rawurlencode($midtransOrderId).'/expire');
        } catch (Throwable $e) {
            Log::error('Gagal menghubungi Midtrans Expire API.', [
                'midtrans_order_id' => $midtransOrderId,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => self::EXPIRE_ERROR,
                'message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.',
            ];
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $statusCode = isset($body['status_code']) ? (string) $body['status_code'] : '';
        $statusMessage = isset($body['status_message']) ? (string) $body['status_message'] : null;

        if ($response->successful() && in_array($statusCode, ['200', '407'], true)) {
            return [
                'status' => self::EXPIRE_SUCCESS,
                'message' => 'Transaksi berhasil di-expire.',
            ];
        }

        if ($response->status() === 404 || $statusCode === '404') {
            return [
                'status' => self::EXPIRE_NOT_FOUND,
                'message' => 'Transaksi tidak ditemukan di Midtrans.',
            ];
        }

        if ($response->status() === 412 || $statusCode === '412') {
            Log::warning('Midtrans menolak expire karena transaksi sudah final.', [
                'midtrans_order_id' => $midtransOrderId,
                'status_code' => $statusCode,
                'status_message' => $statusMessage,
            ]);

            return [
                'status' => self::EXPIRE_FINAL,
                'message' => 'Transaksi sudah final dan tidak dapat di-expire.',
            ];
        }

        Log::error('Midtrans Expire API mengembalikan respons yang tidak dikenali.', [
            'midtrans_order_id' => $midtransOrderId,
            'http_status' => $response->status(),
            'status_code' => $statusCode,
            'status_message' => $statusMessage,
        ]);

        return [
            'status' => self::EXPIRE_ERROR,
            'message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.',
        ];
    }

    /**
     * Ambil status transaksi langsung dari Midtrans Get Status API.
     *
     * 404 (transaksi belum dibuat karena pembeli belum memilih metode) bukan
     * error: hasilnya "not_found" dan pemanggil tidak mengubah data apa pun.
     * Server Key tidak pernah dicatat ke log atau dikembalikan ke pemanggil.
     *
     * @return array{status: string, message: string, payload: array<string, mixed>}
     */
    public function getTransactionStatus(string $midtransOrderId): array
    {
        $serverKey = (string) config('services.midtrans.server_key');

        if ($serverKey === '') {
            Log::error('Server key Midtrans belum dikonfigurasi saat mencoba Get Status.', [
                'midtrans_order_id' => $midtransOrderId,
            ]);

            return [
                'status' => self::STATUS_ERROR,
                'message' => 'Konfigurasi pembayaran tidak tersedia.',
                'payload' => [],
            ];
        }

        try {
            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->timeout(10)
                ->get(self::SANDBOX_API_BASE.'/v2/'.rawurlencode($midtransOrderId).'/status');
        } catch (Throwable $e) {
            Log::error('Gagal menghubungi Midtrans Get Status API.', [
                'midtrans_order_id' => $midtransOrderId,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => self::STATUS_ERROR,
                'message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.',
                'payload' => [],
            ];
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $statusCode = isset($body['status_code']) ? (string) $body['status_code'] : '';

        if ($response->status() === 404 || $statusCode === '404') {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => 'Transaksi belum tersedia di Midtrans.',
                'payload' => [],
            ];
        }

        // Midtrans memakai status_code "407" untuk transaksi yang sudah expire.
        // Respons ini bisa datang dengan HTTP 200 maupun 407; keduanya bukan
        // error selama payload masih memuat transaction_status.
        $hasTransactionStatus = isset($body['transaction_status'])
            && is_string($body['transaction_status'])
            && $body['transaction_status'] !== '';

        if (($response->successful() || $statusCode === '407') && $hasTransactionStatus) {
            return [
                'status' => self::STATUS_OK,
                'message' => 'Status transaksi berhasil diambil.',
                'payload' => $body,
            ];
        }

        Log::error('Midtrans Get Status API mengembalikan respons yang tidak dikenali.', [
            'midtrans_order_id' => $midtransOrderId,
            'http_status' => $response->status(),
            'status_code' => $statusCode,
            'status_message' => isset($body['status_message']) ? (string) $body['status_message'] : null,
        ]);

        return [
            'status' => self::STATUS_ERROR,
            'message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.',
            'payload' => [],
        ];
    }

    /**
     * Ambil status transaksi Snap berdasarkan snap_token.
     *
     * Endpoint ini mengembalikan status lengkap (termasuk transaction_id dan
     * payment_type) untuk transaksi yang dibuat lewat Snap. Dipakai sebagai
     * cadangan karena transaksi DANA tidak bisa di-lookup lewat Get Status API
     * memakai order_id.
     *
     * Hanya status_code "200" dengan seluruh field wajib yang dianggap valid.
     * Kode lain (mis. 407 token kedaluwarsa) belum terverifikasi sehingga
     * diperlakukan sebagai error agar pemanggil mencoba lagi tanpa membatalkan
     * pesanan. Server Key tidak pernah dicatat ke log.
     *
     * @return array{status: string, message: string, payload: array<string, mixed>}
     */
    public function getSnapTransactionStatus(string $snapToken): array
    {
        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->get(self::SNAP_API_BASE.'/snap/v1/transactions/'.rawurlencode($snapToken).'/status');
        } catch (Throwable $e) {
            Log::error('Gagal menghubungi Midtrans Snap Status API.', [
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => self::STATUS_ERROR,
                'message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.',
                'payload' => [],
            ];
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $statusCode = isset($body['status_code']) ? (string) $body['status_code'] : '';

        $requiredFields = ['transaction_id', 'gross_amount', 'order_id', 'payment_type', 'transaction_status'];
        $hasRequiredFields = true;

        foreach ($requiredFields as $field) {
            if (! isset($body[$field]) || ! is_string($body[$field]) || $body[$field] === '') {
                $hasRequiredFields = false;
                break;
            }
        }

        if ($statusCode === '200' && $hasRequiredFields) {
            return [
                'status' => self::STATUS_OK,
                'message' => 'Status transaksi berhasil diambil.',
                'payload' => $body,
            ];
        }

        Log::warning('Midtrans Snap Status API mengembalikan respons yang belum terverifikasi.', [
            'http_status' => $response->status(),
            'status_code' => $statusCode !== '' ? $statusCode : null,
            'status_message' => isset($body['status_message']) ? (string) $body['status_message'] : null,
        ]);

        return [
            'status' => self::STATUS_ERROR,
            'message' => 'Status transaksi belum dapat dipastikan. Silakan coba lagi.',
            'payload' => [],
        ];
    }

    public function buildPayload(Order $order): array
    {
        $order->loadMissing(['items.menu', 'user']);

        $midtransOrderId = $this->generateMidtransOrderId($order);

        $itemDetails = [];
        foreach ($order->items as $item) {
            $name = $item->menu?->nama ?? 'Menu';
            $itemDetails[] = [
                'id' => (string) $item->menu_id,
                'price' => (int) $item->harga_satuan,
                'quantity' => (int) $item->qty,
                'name' => mb_substr($name, 0, 50),
            ];
        }

        $biayaAdmin = (int) $order->biaya_admin;
        if ($biayaAdmin > 0) {
            $itemDetails[] = [
                'id' => 'ADMIN-FEE',
                'price' => $biayaAdmin,
                'quantity' => 1,
                'name' => 'Biaya Admin',
            ];
        }

        $sum = 0;
        foreach ($itemDetails as $detail) {
            $sum += (int) $detail['price'] * (int) $detail['quantity'];
        }

        $grossAmount = (int) $order->total_harga;
        if ($sum !== $grossAmount) {
            throw new \RuntimeException('Jumlah item_details tidak sama dengan gross_amount.');
        }

        $user = $order->user;

        $payload = [
            'transaction_details' => [
                'order_id' => $midtransOrderId,
                'gross_amount' => $grossAmount,
            ],
            'item_details' => $itemDetails,
            'customer_details' => [
                'first_name' => mb_substr((string) ($user?->name ?? 'Pelanggan'), 0, 50),
                'email' => (string) ($user?->email ?? ''),
                'phone' => (string) ($user?->no_hp ?? ''),
            ],
            // Pembeli yang menyelesaikan pembayaran lewat e-wallet/redirect
            // dikembalikan ke halaman pesanannya, bukan ke example.com.
            'callbacks' => [
                'finish' => route('orders.show', $order),
            ],
        ];

        $expiryMinutes = (int) config('kantin.payment_expiry_minutes', 30);

        if ($expiryMinutes > 0) {
            $createdAt = $order->created_at ?? now();
            $deadline = $createdAt->copy()->addMinutes($expiryMinutes);
            $remainingSeconds = $deadline->getTimestamp() - now()->getTimestamp();

            if ($remainingSeconds <= 0) {
                throw new \RuntimeException(self::EXPIRED_WINDOW_MESSAGE);
            }

            $payload['expiry'] = [
                'unit' => 'minutes',
                'duration' => max(self::MIN_EXPIRY_MINUTES, (int) ceil($remainingSeconds / 60)),
            ];
        }

        return $payload;
    }

    public function generateMidtransOrderId(Order $order): string
    {
        // Suffix acak mencegah bentrok saat token baru dibuat pada detik yang
        // sama dengan transaksi sebelumnya untuk pesanan yang sama.
        $base = 'KANTIN-'.$order->id.'-'.now()->format('ymdHis').'-'.Str::lower(Str::random(4));
        $id = mb_substr($base, 0, 50);
        if (strlen($id) > 50) {
            $id = substr($id, 0, 50);
        }

        return $id;
    }
}
