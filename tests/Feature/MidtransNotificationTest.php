<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MidtransNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST-SECRET';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.midtrans.server_key' => self::SERVER_KEY]);
    }

    public function test_valid_settlement_marks_payment_and_order_paid_without_changing_stock(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id)
        );

        $response->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);

        $payment->refresh();
        $this->assertSame('settlement', $payment->transaction_status);
        $this->assertSame('txn-abc', $payment->transaction_id);
        $this->assertSame('qris', $payment->payment_type);
        $this->assertSame('accept', $payment->fraud_status);

        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_invalid_signature_is_rejected_without_changing_data(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id, ['signature_key' => 'signature-palsu'])
        );

        $response->assertForbidden();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_mismatched_gross_amount_is_rejected_without_changing_data(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id, ['gross_amount' => '20000.00'])
        );

        $response->assertStatus(422);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_unknown_order_id_returns_not_found(): void
    {
        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload('KANTIN-999-000000')
        );

        $response->assertNotFound();
    }

    public function test_expire_cancels_order_and_restores_stock_exactly_once(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();
        $payload = $this->payload($payment->midtrans_order_id, ['transaction_status' => 'expire']);

        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);

        // Notifikasi kedaluwarsa kedua tidak boleh menambah stok lagi.
        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
    }

    public function test_deny_cancel_and_failure_mark_failed_and_restore_stock_once(): void
    {
        foreach (['deny', 'cancel', 'failure'] as $transactionStatus) {
            [, $menu, $order, $payment] = $this->makeOrderAndPayment();
            $payload = $this->payload($payment->midtrans_order_id, [
                'transaction_status' => $transactionStatus,
            ]);

            $this->postJson(route('midtrans.notification'), $payload)->assertOk();

            $this->assertSame('failed', $order->fresh()->payment_status);
            $this->assertSame('dibatalkan', $order->fresh()->order_status);
            $this->assertSame(10, $menu->fresh()->stok);

            $this->postJson(route('midtrans.notification'), $payload)->assertOk();

            $this->assertSame('failed', $order->fresh()->payment_status);
            $this->assertSame(10, $menu->fresh()->stok);
        }
    }

    public function test_duplicate_settlement_is_idempotent(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();
        $payload = $this->payload($payment->midtrans_order_id);

        $this->postJson(route('midtrans.notification'), $payload)->assertOk();
        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame('settlement', $payment->fresh()->transaction_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_pending_notification_after_paid_does_not_downgrade_status(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id)
        )->assertOk();

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id, ['transaction_status' => 'pending'])
        )->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_expire_notification_after_paid_does_not_downgrade_status(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id)
        )->assertOk();

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id, ['transaction_status' => 'expire'])
        )->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_capture_with_fraud_challenge_keeps_payment_pending(): void
    {
        [, $menu, $order, $payment] = $this->makeOrderAndPayment();

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id, [
                'transaction_status' => 'capture',
                'fraud_status' => 'challenge',
            ])
        );

        $response->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);

        $payment->refresh();
        $this->assertSame('capture', $payment->transaction_status);
        $this->assertSame('challenge', $payment->fraud_status);
        $this->assertSame(8, $menu->fresh()->stok);
    }

    public function test_webhook_is_accessible_without_login_or_csrf_token(): void
    {
        [, , , $payment] = $this->makeOrderAndPayment();

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id)
        );

        $response->assertOk();
        $this->assertGuest();
    }

    public function test_server_key_is_not_exposed_in_webhook_response(): void
    {
        [, , , $payment] = $this->makeOrderAndPayment();

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($payment->midtrans_order_id)
        );

        $response->assertOk();
        $response->assertDontSee(self::SERVER_KEY, false);
    }

    public function test_expire_for_superseded_payment_keeps_order_pending_and_stock_untouched(): void
    {
        [, $menu, $order, $oldPayment] = $this->makeOrderAndPayment();

        $oldPayment->forceFill(['digantikan_pada' => now()])->save();
        $newPayment = $this->makePayment($order);

        $response = $this->postJson(
            route('midtrans.notification'),
            $this->payload($oldPayment->midtrans_order_id, ['transaction_status' => 'expire'])
        );

        $response->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertSame('expire', $oldPayment->fresh()->transaction_status);
        $this->assertSame('pending', $newPayment->fresh()->transaction_status);
    }

    public function test_expire_for_latest_payment_cancels_order_and_restores_stock_once(): void
    {
        [, $menu, $order, $oldPayment] = $this->makeOrderAndPayment();

        $oldPayment->forceFill(['digantikan_pada' => now()])->save();
        $newPayment = $this->makePayment($order);

        $payload = $this->payload($newPayment->midtrans_order_id, ['transaction_status' => 'expire']);

        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);

        // Notifikasi expire untuk payment lama yang sudah digantikan tidak
        // boleh membatalkan pesanan atau menambah stok lagi.
        $this->postJson(
            route('midtrans.notification'),
            $this->payload($oldPayment->midtrans_order_id, ['transaction_status' => 'expire'])
        )->assertOk();

        $this->assertSame('expired', $order->fresh()->payment_status);
        $this->assertSame('dibatalkan', $order->fresh()->order_status);
        $this->assertSame(10, $menu->fresh()->stok);
        $this->assertSame('expire', $oldPayment->fresh()->transaction_status);
        $this->assertSame('expire', $newPayment->fresh()->transaction_status);
    }

    public function test_settlement_for_superseded_payment_marks_order_paid_without_stock_change(): void
    {
        [, $menu, $order, $oldPayment] = $this->makeOrderAndPayment();

        $oldPayment->forceFill(['digantikan_pada' => now()])->save();
        $this->makePayment($order);

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($oldPayment->midtrans_order_id)
        )->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertSame('settlement', $oldPayment->fresh()->transaction_status);
    }

    public function test_second_settlement_from_another_payment_keeps_order_paid_and_warns(): void
    {
        [, $menu, $order, $firstPayment] = $this->makeOrderAndPayment();

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($firstPayment->midtrans_order_id)
        )->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(8, $menu->fresh()->stok);

        $secondPayment = $this->makePayment($order);

        Log::spy();

        $this->postJson(
            route('midtrans.notification'),
            $this->payload($secondPayment->midtrans_order_id)
        )->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('baru', $order->fresh()->order_status);
        $this->assertSame(8, $menu->fresh()->stok);
        $this->assertSame('settlement', $secondPayment->fresh()->transaction_status);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'pembayaran ganda'))
            ->once();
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
     * @param  array<string, mixed>  $overrides
     */
    private function payload(string $orderId, array $overrides = []): array
    {
        $payload = array_merge([
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '21000.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'txn-abc',
            'payment_type' => 'qris',
            'fraud_status' => 'accept',
        ], $overrides);

        $payload['signature_key'] = $overrides['signature_key'] ?? hash(
            'sha512',
            $payload['order_id']
                .$payload['status_code']
                .$payload['gross_amount']
                .config('services.midtrans.server_key')
        );

        return $payload;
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
