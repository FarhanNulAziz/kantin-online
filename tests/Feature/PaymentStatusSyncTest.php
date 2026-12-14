<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\MidtransService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PaymentStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST-SECRET';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.midtrans.server_key' => self::SERVER_KEY]);

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_settlement_from_get_status_marks_order_paid_without_webhook(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment));

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'paid',
                'order_status' => 'baru',
                'label_pembayaran' => 'Lunas',
            ]);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('settlement', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://api.sandbox.midtrans.com/v2/'.$payment->midtrans_order_id.'/status');
    }

    public function test_not_found_response_leaves_order_unchanged(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus([
            'status_code' => '404',
            'status_message' => 'Transaction not found.',
        ], 404, true);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'pending',
                'order_status' => 'baru',
            ]);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_expire_from_get_status_cancels_order_and_restores_stock_exactly_once(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment, [
            'transaction_status' => 'expire',
        ]));

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
                'label_pembayaran' => 'Kedaluwarsa',
            ]);

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertSame('expire', $payment->fresh()->transaction_status);

        // Panggilan berikutnya tidak boleh menambah stok lagi.
        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame(10, $menu->fresh()->stok);
        Http::assertSentCount(1);
    }

    public function test_mismatched_order_id_is_ignored_and_logged(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment, [
            'order_id' => 'KANTIN-999-lain',
        ]));

        Log::spy();

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'order_id'))
            ->once();
    }

    public function test_mismatched_gross_amount_is_ignored_and_logged(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment, [
            'gross_amount' => '999.00',
        ]));

        Log::spy();

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'Nominal'))
            ->once();
    }

    public function test_paid_order_is_not_downgraded_by_synchronization(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $order->forceFill(['payment_status' => 'paid'])->save();

        $this->fakeStatus($this->statusPayload($payment, [
            'transaction_status' => 'expire',
        ]));

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'paid',
                'order_status' => 'baru',
            ]);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);

        // Pesanan yang sudah lunas tidak perlu dipanggilkan ke Midtrans.
        Http::assertNothingSent();
    }

    public function test_expire_for_superseded_payment_does_not_cancel_order(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        // Payment terbaru sudah ditandai digantikan tetapi transaksi baru belum
        // sempat dibuat; expire dari transaksi lama tidak boleh membatalkan order.
        $payment->forceFill(['digantikan_pada' => now()])->save();

        $this->fakeStatus($this->statusPayload($payment, [
            'transaction_status' => 'expire',
        ]));

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'pending',
                'order_status' => 'baru',
            ]);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertSame('expire', $payment->fresh()->transaction_status);
    }

    public function test_other_user_is_forbidden_and_midtrans_is_not_called(): void
    {
        [, , $order] = $this->makeOrderAndPayment();

        $other = User::factory()->create();

        $this->actingAs($other)
            ->getJson(route('orders.status', $order))
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        [, , $order] = $this->makeOrderAndPayment();

        $this->get(route('orders.status', $order))
            ->assertRedirect(route('login'));
    }

    public function test_rapid_calls_are_rate_limited_per_order(): void
    {
        [$user, , $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment, [
            'transaction_status' => 'pending',
        ]));

        $this->actingAs($user)->getJson(route('orders.status', $order))->assertOk();
        $this->actingAs($user)->getJson(route('orders.status', $order))->assertOk();

        // Panggilan kedua dalam jendela cooldown tidak menyentuh Midtrans.
        Http::assertSentCount(1);
    }

    public function test_get_status_network_error_is_logged_and_does_not_change_data(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        Log::spy();

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => str_contains($message, 'Get Status'))
            ->once();
    }

    public function test_server_key_is_not_exposed_in_status_response_or_order_page(): void
    {
        [$user, , $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment));

        $statusResponse = $this->actingAs($user)->getJson(route('orders.status', $order));
        $statusResponse->assertOk();
        $statusResponse->assertDontSee(self::SERVER_KEY, false);

        $pageResponse = $this->actingAs($user)->get(route('orders.show', $order));
        $pageResponse->assertOk();
        $pageResponse->assertDontSee(self::SERVER_KEY, false);
    }

    public function test_order_page_offers_manual_check_after_polling_window(): void
    {
        [$user, , $order] = $this->makeOrderAndPayment();

        $response = $this->actingAs($user)->get(route('orders.show', $order));

        $response->assertOk();
        $response->assertSee('Periksa Status Pembayaran', false);
        $response->assertSee('Belum terkonfirmasi. Klik tombol di bawah untuk memeriksa lagi', false);
        $response->assertSee('Menunggu Pembayaran', false);
        $response->assertDontSee('Pesanan Anda akan diproses oleh admin', false);
        $response->assertDontSee(self::SERVER_KEY, false);
    }

    public function test_get_transaction_status_treats_http_404_as_not_found(): void
    {
        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'Transaction not found.',
            ], 404),
        ]);

        $result = (new MidtransService)->getTransactionStatus('KANTIN-1-pending');

        $this->assertSame(MidtransService::STATUS_NOT_FOUND, $result['status']);
        $this->assertSame([], $result['payload']);
        $this->assertStringNotContainsString(self::SERVER_KEY, json_encode($result) ?: '');
    }

    public function test_get_transaction_status_accepts_expire_407_with_http_200_or_407(): void
    {
        foreach ([200, 407] as $httpStatus) {
            Http::fake([
                'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                    'status_code' => '407',
                    'status_message' => 'Success, transaction is expired',
                    'order_id' => 'KANTIN-1-407',
                    'gross_amount' => '21000.00',
                    'transaction_status' => 'expire',
                    'fraud_status' => 'accept',
                ], $httpStatus),
            ]);

            $result = (new MidtransService)->getTransactionStatus('KANTIN-1-407');

            $this->assertSame(
                MidtransService::STATUS_OK,
                $result['status'],
                'HTTP '.$httpStatus.' dengan status_code 407 harus dianggap valid.'
            );
            $this->assertSame('expire', $result['payload']['transaction_status']);
            $this->assertStringNotContainsString(self::SERVER_KEY, json_encode($result) ?: '');
        }
    }

    public function test_407_expire_from_get_status_cancels_order_and_restores_stock_exactly_once(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment, [
            'status_code' => '407',
            'status_message' => 'Success, transaction is expired',
            'transaction_status' => 'expire',
        ]), 407);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
                'label_pembayaran' => 'Kedaluwarsa',
            ]);

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertSame('expire', $payment->fresh()->transaction_status);

        // Panggilan berikutnya tidak boleh menambah stok lagi dan tidak perlu
        // memanggil Midtrans karena pesanan sudah final.
        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame(10, $menu->fresh()->stok);
        Http::assertSentCount(1);
    }

    public function test_past_due_not_found_from_get_status_expires_transaction_and_cancels_order(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $order->forceFill(['created_at' => now()->subMinutes(31)])->save();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'Transaction not found.',
            ], 404),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'Transaction not found.',
            ], 404),
            'api.sandbox.midtrans.com/v2/*/expire' => Http::response([
                'status_code' => '407',
                'status_message' => 'Success, transaction has expired',
                'transaction_status' => 'expire',
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
            ]);

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://api.sandbox.midtrans.com/v2/'.$payment->midtrans_order_id.'/expire');
    }

    public function test_status_endpoint_cancels_past_due_order_without_payment(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $payment->delete();
        $order->forceFill(['created_at' => now()->subMinutes(31)])->save();

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
            ]);

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        Http::assertNothingSent();
    }

    public function test_order_page_shows_timeout_message_and_hides_payment_buttons_after_deadline(): void
    {
        [$user, , $order] = $this->makeOrderAndPayment();

        $order->forceFill(['created_at' => now()->subMinutes(31)])->save();

        $response = $this->actingAs($user)->get(route('orders.show', $order));

        $response->assertOk();
        $response->assertSee('Waktu pembayaran habis. Memeriksa status terakhir...', false);
        $response->assertDontSee('Jendela pembayaran ditutup', false);
        $response->assertDontSee('Bayar Sekarang', false);
        $response->assertDontSee('Ganti Metode Pembayaran', false);
    }

    public function test_order_page_shows_expired_message_after_cancellation(): void
    {
        [$user, , $order] = $this->makeOrderAndPayment();

        $order->forceFill([
            'payment_status' => 'expired',
            'order_status' => 'dibatalkan',
        ])->save();

        $response = $this->actingAs($user)->get(route('orders.show', $order));

        $response->assertOk();
        $response->assertSee('Pembayaran kedaluwarsa, pesanan dibatalkan', false);
        $response->assertDontSee('Bayar Sekarang', false);
        $response->assertDontSee('Ganti Metode Pembayaran', false);
        $response->assertDontSee(self::SERVER_KEY, false);
    }

    public function test_dana_settlement_from_snap_status_marks_order_paid_when_core_status_not_found(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 200),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response(
                $this->snapPayload($payment),
                200
            ),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'paid',
                'label_pembayaran' => 'Lunas',
            ]);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('settlement', $payment->fresh()->transaction_status);
        $this->assertSame('dana', $payment->fresh()->payment_type);
        $this->assertSame('A1-snap-dana', $payment->fresh()->transaction_id);
        $this->assertSame(8, $menu->fresh()->stok);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://app.sandbox.midtrans.com/snap/v1/transactions/'.$payment->snap_token.'/status');
    }

    public function test_dana_pending_from_snap_status_stores_metadata_without_marking_paid(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 200),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response(
                $this->snapPayload($payment, ['transaction_status' => 'pending']),
                200
            ),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertSame('dana', $payment->fresh()->payment_type);
        $this->assertSame('A1-snap-dana', $payment->fresh()->transaction_id);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_snap_pending_then_snap_error_past_due_does_not_cancel_order(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 200),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response(
                $this->snapPayload($payment, ['transaction_status' => 'pending']),
                200
            ),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);

        $this->assertSame('dana', $payment->fresh()->payment_type);
        $this->assertNotNull($payment->fresh()->transaction_id);

        // Lewatkan batas waktu lalu Snap mengembalikan respons belum valid.
        $order->forceFill(['created_at' => now()->subMinutes(31)])->save();
        Cache::flush();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 200),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response([
                'status_code' => '407',
                'status_message' => 'token has expired',
            ], 407),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'pending',
                'order_status' => 'baru',
            ]);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_snap_final_expire_after_deadline_cancels_and_restores_stock_once(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $payment->forceFill([
            'payment_type' => 'dana',
            'transaction_id' => 'A1-snap-dana',
        ])->save();

        $order->forceFill(['created_at' => now()->subMinutes(31)])->save();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 200),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response(
                $this->snapPayload($payment, ['transaction_status' => 'expire']),
                200
            ),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
            ]);

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertSame('expire', $payment->fresh()->transaction_status);
    }

    public function test_never_observed_snap_error_past_due_still_cancels_order(): void
    {
        [$user, $menu, $order] = $this->makeOrderAndPayment();

        $order->forceFill(['created_at' => now()->subMinutes(31)])->save();

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 200),
            'app.sandbox.midtrans.com/snap/v1/transactions/*/status' => Http::response([
                'status_code' => '407',
                'status_message' => 'token has expired',
            ], 407),
            'api.sandbox.midtrans.com/v2/*/expire' => Http::response([
                'status_code' => '407',
                'status_message' => 'Success, transaction has expired',
                'transaction_status' => 'expire',
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson([
                'payment_status' => 'expired',
                'order_status' => 'dibatalkan',
            ]);

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
    }

    public function test_core_status_success_does_not_call_snap_status(): void
    {
        [$user, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment));

        $this->actingAs($user)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertJson(['payment_status' => 'paid']);

        $this->assertSame(8, $menu->fresh()->stok);

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains(
            $request->url(),
            '/snap/v1/transactions/'
        ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function statusPayload(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'status_code' => '200',
            'status_message' => 'Success',
            'transaction_id' => 'txn-sync',
            'order_id' => $payment->midtrans_order_id,
            'gross_amount' => number_format((float) $payment->jumlah, 2, '.', ''),
            'payment_type' => 'qris',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function snapPayload(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'status_code' => '200',
            'status_message' => 'Success, transaction is found',
            'transaction_id' => 'A1-snap-dana',
            'order_id' => $payment->midtrans_order_id,
            'gross_amount' => number_format((float) $payment->jumlah, 2, '.', ''),
            'payment_type' => 'dana',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function fakeStatus(array $body, int $httpStatus = 200, bool $fakeSnapError = false): void
    {
        $fakes = [
            'api.sandbox.midtrans.com/v2/*/status' => Http::response($body, $httpStatus),
        ];

        if ($fakeSnapError) {
            $fakes['app.sandbox.midtrans.com/snap/v1/transactions/*/status'] = Http::response([
                'status_code' => '404',
                'status_message' => 'Transaction not found.',
            ], 404);
        }

        Http::fake($fakes);
    }

    /**
     * @return array{0: User, 1: Menu, 2: Order, 3: Payment}
     */
    private function makeOrderAndPayment(): array
    {
        $user = User::factory()->create();

        $menu = Menu::create([
            'nama' => 'Menu Uji',
            'kategori' => 'makanan',
            'harga' => 10000,
            'stok' => 10,
            'is_available' => true,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'order_type' => 'takeaway',
            'payment_method' => 'online',
            'subtotal' => 20000,
            'biaya_admin' => 1000,
            'total_harga' => 21000,
            'payment_status' => 'pending',
            'order_status' => 'baru',
        ]);

        $order->items()->create([
            'menu_id' => $menu->id,
            'qty' => 2,
            'harga_satuan' => 10000,
        ]);

        // Simulasikan stok yang sudah dipotong saat checkout.
        $menu->decrement('stok', 2);

        $payment = Payment::create([
            'order_id' => $order->id,
            'midtrans_order_id' => 'KANTIN-'.$order->id.'-123456',
            'transaction_status' => 'pending',
            'snap_token' => 'snap-token-123',
            'jumlah' => $order->total_harga,
        ]);

        return [$user, $menu, $order, $payment];
    }
}
