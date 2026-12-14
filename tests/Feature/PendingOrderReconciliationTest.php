<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PendingOrderReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST-SECRET';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.server_key' => self::SERVER_KEY,
            'kantin.payment_expiry_minutes' => 30,
        ]);

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_command_cancels_pending_order_past_deadline_and_restores_stock_once(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

        $this->fakeStatus($this->statusPayload($payment, [
            'status_code' => '407',
            'transaction_status' => 'expire',
        ]), 407);

        $output = $this->runReconcileCommand();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertSame('expire', $payment->fresh()->transaction_status);
        $this->assertStringContainsString('Diproses: 1', $output);
        $this->assertStringContainsString('Dibatalkan: 1', $output);

        // Putaran berikutnya tidak memproses pesanan yang sudah final dan stok
        // tidak bertambah lagi.
        $output = $this->runReconcileCommand();

        $this->assertSame(10, $menu->fresh()->stok);
        Http::assertSentCount(1);
    }

    public function test_command_does_not_touch_order_before_deadline(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->fakeStatus($this->statusPayload($payment, [
            'transaction_status' => 'expire',
        ]));

        $output = $this->runReconcileCommand();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertStringContainsString('Tidak ada pesanan pending', $output);
        Http::assertNothingSent();
    }

    public function test_command_marks_paid_when_get_status_reports_settlement(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

        $this->fakeStatus($this->statusPayload($payment));

        $output = $this->runReconcileCommand();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('settlement', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertStringContainsString('Dibayar: 1', $output);
        $this->assertStringContainsString('Dibatalkan: 0', $output);
    }

    public function test_command_expires_and_cancels_when_get_status_is_not_found(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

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

        $output = $this->runReconcileCommand();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertStringContainsString('Dibatalkan: 1', $output);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://api.sandbox.midtrans.com/v2/'.$payment->midtrans_order_id.'/expire');
    }

    public function test_command_does_not_cancel_on_get_status_network_error(): void
    {
        [, $menu, $order] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
        Log::spy();

        $output = $this->runReconcileCommand();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertStringContainsString('Gagal: 1', $output);

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => str_contains($message, 'Get Status'))
            ->once();
    }

    public function test_command_does_not_cancel_when_expire_api_returns_error(): void
    {
        [, $menu, $order] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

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
                'status_code' => '500',
                'status_message' => 'Internal error',
            ], 500),
        ]);

        $output = $this->runReconcileCommand();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertStringContainsString('Gagal: 1', $output);
    }

    public function test_command_does_not_cancel_superseded_payment(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

        $payment->forceFill(['digantikan_pada' => now()])->save();

        $this->fakeStatus($this->statusPayload($payment, [
            'transaction_status' => 'expire',
        ]));

        $output = $this->runReconcileCommand();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertSame('expire', $payment->fresh()->transaction_status);
        $this->assertStringContainsString('Dilewati: 1', $output);
    }

    public function test_command_does_not_cancel_order_that_has_settled_payment(): void
    {
        [, $menu, $order, $settledPayment] = $this->makeOrderAndPayment();

        $settledPayment->forceFill([
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ])->save();

        $latestPayment = $this->makePayment($order);

        $this->markPastDue($order);

        $this->fakeStatus($this->statusPayload($latestPayment, [
            'transaction_status' => 'expire',
        ]));

        $output = $this->runReconcileCommand();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertStringContainsString('Dilewati: 1', $output);
    }

    public function test_command_does_not_touch_cod_orders(): void
    {
        [, $menu, $order] = $this->makeOnlineOrder([
            'payment_method' => 'cod',
            'payment_status' => 'cod_pending',
        ]);
        $this->markPastDue($order);

        $output = $this->runReconcileCommand();

        $this->assertSame('cod_pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertStringContainsString('Tidak ada pesanan pending', $output);
        Http::assertNothingSent();
    }

    public function test_command_cancels_past_due_online_order_without_payment(): void
    {
        [, $menu, $order] = $this->makeOnlineOrder();
        $this->markPastDue($order);

        $output = $this->runReconcileCommand();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertStringContainsString('Dibatalkan: 1', $output);
        Http::assertNothingSent();
    }

    public function test_command_continues_to_next_order_after_a_network_error(): void
    {
        [, , $firstOrder, $firstPayment] = $this->makeOrderAndPayment();
        $this->markPastDue($firstOrder);

        [, $secondMenu, $secondOrder, $secondPayment] = $this->makeOrderAndPayment();
        $this->markPastDue($secondOrder);

        Http::fake(function (ClientRequest $request) use ($firstPayment, $secondPayment) {
            if (str_contains($request->url(), (string) $firstPayment->midtrans_order_id)) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response($this->statusPayload($secondPayment, [
                'transaction_status' => 'expire',
            ]), 200);
        });

        $output = $this->runReconcileCommand();

        $this->assertSame('pending', $firstOrder->fresh()->payment_status);
        $this->assertSame('expired', $secondOrder->fresh()->payment_status);
        $this->assertSame('dibatalkan', $secondOrder->fresh()->order_status);
        $this->assertSame(10, $secondMenu->fresh()->stok);
        $this->assertStringContainsString('Diproses: 2', $output);
        $this->assertStringContainsString('Dibatalkan: 1', $output);
        $this->assertStringContainsString('Gagal: 1', $output);
    }

    public function test_server_key_is_not_exposed_in_command_output_logs_or_order_page(): void
    {
        [$user, , $order, $payment] = $this->makeOrderAndPayment();
        $this->markPastDue($order);

        $this->fakeStatus($this->statusPayload($payment, [
            'status_code' => '407',
            'transaction_status' => 'expire',
        ]), 407);

        $logLines = [];
        Log::listen(function ($message) use (&$logLines) {
            $logLines[] = $message->message.' '.json_encode($message->context);
        });

        $output = $this->runReconcileCommand();

        $this->assertStringContainsString('Dibatalkan: 1', $output);
        $this->assertStringNotContainsString(self::SERVER_KEY, $output);
        $this->assertStringNotContainsString(self::SERVER_KEY, implode("\n", $logLines));

        $page = $this->actingAs($user)->get(route('orders.show', $order));

        $page->assertOk();
        $page->assertSee('Pembayaran kedaluwarsa, pesanan dibatalkan', false);
        $page->assertDontSee(self::SERVER_KEY, false);
    }

    private function runReconcileCommand(): string
    {
        $exitCode = Artisan::call('orders:reconcile-pending');

        $this->assertSame(0, $exitCode);

        return Artisan::output();
    }

    /**
     * @param  array<string, mixed>  $orderOverrides
     * @return array{0: User, 1: Menu, 2: Order}
     */
    private function makeOnlineOrder(array $orderOverrides = []): array
    {
        $user = User::factory()->create();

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
            'subtotal' => 20000,
            'biaya_admin' => 1000,
            'total_harga' => 21000,
            'payment_status' => 'pending',
            'order_status' => 'baru',
        ], $orderOverrides));

        $order->items()->create([
            'menu_id' => $menu->id,
            'qty' => 2,
            'harga_satuan' => 10000,
        ]);

        // Simulasikan stok yang sudah dipotong saat checkout.
        $menu->decrement('stok', 2);

        return [$user, $menu, $order];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePayment(Order $order, array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'order_id' => $order->id,
            'midtrans_order_id' => 'KANTIN-'.$order->id.'-'.uniqid(),
            'transaction_status' => 'pending',
            'snap_token' => 'snap-token-'.uniqid(),
            'jumlah' => $order->total_harga,
        ], $overrides));
    }

    /**
     * @return array{0: User, 1: Menu, 2: Order, 3: Payment}
     */
    private function makeOrderAndPayment(): array
    {
        [$user, $menu, $order] = $this->makeOnlineOrder();

        $payment = $this->makePayment($order);

        return [$user, $menu, $order, $payment];
    }

    private function markPastDue(Order $order, int $minutes = 32): void
    {
        $order->forceFill(['created_at' => now()->subMinutes($minutes)])->save();
        $order->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function statusPayload(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'status_code' => '200',
            'status_message' => 'Success',
            'transaction_id' => 'txn-reconcile',
            'order_id' => $payment->midtrans_order_id,
            'gross_amount' => number_format((float) $payment->jumlah, 2, '.', ''),
            'payment_type' => 'qris',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function fakeStatus(array $body, int $httpStatus = 200): void
    {
        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => Http::response($body, $httpStatus),
        ]);
    }
}
