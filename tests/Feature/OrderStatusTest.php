<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_read_order_status(): void
    {
        $owner = User::factory()->create();
        $order = $this->makeOrder($owner);

        $this->actingAs($owner)
            ->getJson(route('orders.status', $order))
            ->assertOk()
            ->assertExactJson([
                'payment_status' => 'pending',
                'order_status' => 'baru',
                'label_pembayaran' => 'Menunggu Pembayaran',
                'label_status_pesanan' => 'Baru',
                'is_final' => false,
            ]);
    }

    public function test_other_user_cannot_read_order_status(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->makeOrder($owner);

        $this->actingAs($other)
            ->getJson(route('orders.status', $order))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $owner = User::factory()->create();
        $order = $this->makeOrder($owner);

        $this->get(route('orders.status', $order))
            ->assertRedirect(route('login'));
    }

    private function makeOrder(User $user): Order
    {
        return Order::create([
            'user_id' => $user->id,
            'order_type' => 'takeaway',
            'payment_method' => 'online',
            'subtotal' => 10000,
            'biaya_admin' => 1000,
            'total_harga' => 11000,
            'payment_status' => 'pending',
            'order_status' => 'baru',
        ]);
    }
}
