<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\MidtransService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ChangePaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST-SECRET';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.midtrans.server_key' => self::SERVER_KEY]);
    }

    public function test_owner_with_pending_payment_gets_new_token_and_marks_old_payment(): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);
        $oldPayment = $this->makePayment($order);

        $this->mock(MidtransService::class, function ($mock) use ($oldPayment) {
            $mock->shouldReceive('expireTransaction')
                ->once()
                ->with($oldPayment->midtrans_order_id)
                ->andReturn(['status' => MidtransService::EXPIRE_SUCCESS, 'message' => 'Berhasil.']);
            $mock->shouldReceive('createSnapToken')
                ->once()
                ->andReturn([
                    'token' => 'new-token',
                    'order_id' => 'KANTIN-'.$oldPayment->order_id.'-new',
                ]);
        });

        $response = $this->actingAs($user)->postJson(route('orders.change-method', $order));

        $response->assertOk()->assertJson(['token' => 'new-token']);
        $this->assertNotNull($oldPayment->fresh()->digantikan_pada);

        $newPayment = Payment::query()->where('order_id', $order->id)->latest('id')->first();
        $this->assertNotSame($oldPayment->id, $newPayment->id);
        $this->assertNotSame($oldPayment->midtrans_order_id, $newPayment->midtrans_order_id);
        $this->assertSame('new-token', $newPayment->snap_token);
        $this->assertSame($order->total_harga, $newPayment->jumlah);
        $response->assertDontSee(self::SERVER_KEY, false);
    }

    public function test_missing_midtrans_transaction_still_returns_token_without_expire(): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldNotReceive('expireTransaction');
            $mock->shouldReceive('createSnapToken')->once()->andReturn([
                'token' => 'fresh-token',
                'order_id' => 'KANTIN-1-fresh',
            ]);
        });

        $response = $this->actingAs($user)->postJson(route('orders.change-method', $order));

        $response->assertOk()->assertJson(['token' => 'fresh-token']);
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
    }

    public function test_expire_not_found_still_returns_new_token(): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);
        $oldPayment = $this->makePayment($order);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldReceive('expireTransaction')->once()->andReturn([
                'status' => MidtransService::EXPIRE_NOT_FOUND,
                'message' => 'Transaksi tidak ditemukan.',
            ]);
            $mock->shouldReceive('createSnapToken')->once()->andReturn([
                'token' => 'token-setelah-404',
                'order_id' => 'KANTIN-1-after-404',
            ]);
        });

        $response = $this->actingAs($user)->postJson(route('orders.change-method', $order));

        $response->assertOk()->assertJson(['token' => 'token-setelah-404']);
        $this->assertSame(2, Payment::where('order_id', $order->id)->count());
    }

    public function test_final_transaction_returns_409_and_clears_replacement_mark(): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);
        $oldPayment = $this->makePayment($order);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldReceive('expireTransaction')->once()->andReturn([
                'status' => MidtransService::EXPIRE_FINAL,
                'message' => 'Transaksi sudah final.',
            ]);
            $mock->shouldNotReceive('createSnapToken');
        });
        Log::spy();

        $response = $this->actingAs($user)->postJson(route('orders.change-method', $order));

        $response->assertStatus(409)->assertJson(['message' => 'Pembayaran sudah diterima/sedang diproses']);
        $this->assertNull($oldPayment->fresh()->digantikan_pada);
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'sudah final'))
            ->once();
    }

    public function test_api_error_returns_502_and_clears_replacement_mark(): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);
        $oldPayment = $this->makePayment($order);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldReceive('expireTransaction')->once()->andReturn([
                'status' => MidtransService::EXPIRE_ERROR,
                'message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.',
            ]);
            $mock->shouldNotReceive('createSnapToken');
        });
        Log::spy();

        $response = $this->actingAs($user)->postJson(route('orders.change-method', $order));

        $response->assertStatus(502)->assertJson(['message' => 'Gagal menghubungi Midtrans. Silakan coba lagi.']);
        $this->assertNull($oldPayment->fresh()->digantikan_pada);
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_other_user_is_forbidden(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($owner);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldNotReceive('expireTransaction');
            $mock->shouldNotReceive('createSnapToken');
        });

        $this->actingAs($other)
            ->postJson(route('orders.change-method', $order))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $order = $this->makeOnlinePendingOrder(User::factory()->create());

        $this->post(route('orders.change-method', $order))->assertRedirect(route('login'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('ineligibleOrders')]
    public function test_rejects_ineligible_orders_with_422(string $label, array $overrides): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user, $overrides);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldNotReceive('expireTransaction');
            $mock->shouldNotReceive('createSnapToken');
        });

        $this->actingAs($user)
            ->postJson(route('orders.change-method', $order))
            ->assertStatus(422);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function ineligibleOrders(): array
    {
        return [
            'cod' => ['cod', [
                'payment_method' => 'cod',
                'payment_status' => 'cod_pending',
            ]],
            'paid' => ['paid', ['payment_status' => 'paid']],
            'cancelled' => ['cancelled', ['order_status' => 'dibatalkan']],
        ];
    }

    public function test_new_token_keeps_amounts_consistent_and_hides_server_key(): void
    {
        config(['services.midtrans.server_key' => self::SERVER_KEY]);
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);
        $oldPayment = $this->makePayment($order);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldReceive('expireTransaction')->once()->andReturn([
                'status' => MidtransService::EXPIRE_SUCCESS,
                'message' => 'Berhasil.',
            ]);
            $mock->shouldReceive('createSnapToken')->once()->andReturnUsing(function (Order $currentOrder): array {
                $payload = (new MidtransService)->buildPayload($currentOrder);

                return [
                    'token' => 'token-aman',
                    'order_id' => $payload['transaction_details']['order_id'],
                ];
            });
        });

        $response = $this->actingAs($user)->postJson(route('orders.change-method', $order));
        $response->assertOk()->assertJson(['token' => 'token-aman']);

        $payload = (new MidtransService)->buildPayload($order->fresh());
        $itemTotal = 0;
        foreach ($payload['item_details'] as $detail) {
            $itemTotal += $detail['price'] * $detail['quantity'];
        }

        $this->assertSame($payload['transaction_details']['gross_amount'], $itemTotal);
        $this->assertSame($order->total_harga, $payload['transaction_details']['gross_amount']);
        $this->assertSame('ADMIN-FEE', $payload['item_details'][1]['id']);
        $response->assertDontSee(self::SERVER_KEY, false);
        $this->assertNotNull($oldPayment->fresh()->digantikan_pada);
    }

    public function test_order_show_hides_server_key_and_offers_change_button_after_replacement(): void
    {
        $user = User::factory()->create();
        $order = $this->makeOnlinePendingOrder($user);
        $this->makePayment($order);

        $this->mock(MidtransService::class, function ($mock) {
            $mock->shouldReceive('expireTransaction')->once()->andReturn([
                'status' => MidtransService::EXPIRE_SUCCESS,
                'message' => 'Berhasil.',
            ]);
            $mock->shouldReceive('createSnapToken')->once()->andReturn([
                'token' => 'token-tampilan',
                'order_id' => 'KANTIN-1-tampilan',
            ]);
        });

        $this->actingAs($user)->postJson(route('orders.change-method', $order))->assertOk();

        $response = $this->actingAs($user)->get(route('orders.show', $order));

        $response->assertOk();
        $response->assertDontSee(self::SERVER_KEY, false);
        $response->assertSee('Bayar Sekarang', false);
        $response->assertSee('Ganti Metode Pembayaran', false);
        $response->assertSee(route('orders.change-method', $order), false);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('expireApiResponses')]
    public function test_expire_transaction_maps_midtrans_responses(int $httpStatus, array $body, string $expectedStatus): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.sandbox.midtrans.com/v2/*' => Http::response($body, $httpStatus),
        ]);

        $result = (new MidtransService)->expireTransaction('KANTIN-1-pending');

        $this->assertSame($expectedStatus, $result['status']);
        $this->assertStringNotContainsString(self::SERVER_KEY, json_encode($result) ?: '');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.sandbox.midtrans.com/v2/KANTIN-1-pending/expire');
    }

    /**
     * @return array<string, array{0: int, 1: array<string, mixed>, 2: string}>
     */
    public static function expireApiResponses(): array
    {
        return [
            'success' => [200, [
                'status_code' => '407',
                'transaction_status' => 'expire',
            ], MidtransService::EXPIRE_SUCCESS],
            'not found' => [404, [
                'status_code' => '404',
                'status_message' => 'Transaction not found.',
            ], MidtransService::EXPIRE_NOT_FOUND],
            'http 412' => [412, [
                'status_code' => '412',
                'status_message' => 'Merchant cannot modify the status of the transaction',
            ], MidtransService::EXPIRE_FINAL],
            'body 412' => [200, [
                'status_code' => '412',
                'status_message' => 'Transaction status cannot be updated.',
            ], MidtransService::EXPIRE_FINAL],
            'server error' => [500, [
                'status_code' => '500',
            ], MidtransService::EXPIRE_ERROR],
        ];
    }

    public function test_token_expiry_uses_remaining_order_window_rounded_up(): void
    {
        $this->freezeTime();
        config(['kantin.payment_expiry_minutes' => 30]);
        $order = $this->makeOnlinePendingOrder(User::factory()->create());

        $payload = (new MidtransService)->buildPayload($order);
        $this->assertSame(30, $payload['expiry']['duration']);

        $this->travel(25)->minutes();
        $payload = (new MidtransService)->buildPayload($order->fresh());
        $this->assertSame(5, $payload['expiry']['duration']);

        $order->forceFill(['created_at' => now()->subMinutes(29)->subSeconds(55)])->save();
        $payload = (new MidtransService)->buildPayload($order->fresh());
        $this->assertSame(1, $payload['expiry']['duration']);
    }

    public function test_token_creation_is_rejected_when_payment_window_has_closed(): void
    {
        $this->freezeTime();
        config(['kantin.payment_expiry_minutes' => 30]);
        $order = $this->makeOnlinePendingOrder(User::factory()->create());
        $order->forceFill(['created_at' => now()->subMinutes(30)])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(MidtransService::EXPIRED_WINDOW_MESSAGE);

        (new MidtransService)->buildPayload($order->fresh());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOnlinePendingOrder(User $user, array $overrides = []): Order
    {
        $menu = Menu::create([
            'nama' => 'Menu Uji',
            'kategori' => 'makanan',
            'harga' => 10000,
            'stok' => 10,
            'is_available' => true,
        ]);

        $order = Order::create(array_merge([
            'user_id' => $user->id,
            'order_type' => 'takeaway',
            'payment_method' => 'online',
            'subtotal' => 10000,
            'biaya_admin' => 1000,
            'total_harga' => 11000,
            'payment_status' => 'pending',
            'order_status' => 'baru',
        ], $overrides));
        $order->items()->create([
            'menu_id' => $menu->id,
            'qty' => 1,
            'harga_satuan' => 10000,
        ]);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePayment(Order $order, array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'order_id' => $order->id,
            'midtrans_order_id' => 'KANTIN-'.$order->id.'-old',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'snap_token' => 'old-token',
            'jumlah' => $order->total_harga,
        ], $overrides));
    }
}
