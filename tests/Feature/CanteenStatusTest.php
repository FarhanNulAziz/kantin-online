<?php

namespace Tests\Feature;

use App\Models\CanteenStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesOrders;
use Tests\TestCase;

class CanteenStatusTest extends TestCase
{
    use CreatesOrders;
    use RefreshDatabase;

    public function test_admin_can_update_canteen_status(): void
    {
        $admin = User::factory()->create();
        $admin->role = 'admin';
        $admin->save();

        $response = $this->actingAs($admin)->patch(route('admin.canteen-status.update'), [
            'status' => 'penuh',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('canteen_statuses', [
            'status' => 'penuh',
            'updated_by' => $admin->id,
        ]);
    }

    public function test_admin_pages_render_with_admin_layout(): void
    {
        $admin = User::factory()->create();
        $admin->role = 'admin';
        $admin->save();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Dashboard Admin')
            ->assertSee('Admin Panel');

        $this->actingAs($admin)->get(route('admin.menus.index'))
            ->assertOk()
            ->assertSee('Kelola Menu');

        $this->actingAs($admin)->get(route('admin.menus.create'))
            ->assertOk()
            ->assertSee('Tambah Menu');
    }

    public function test_customer_can_save_takeaway_order_type_in_session(): void
    {
        $response = $this->patch(route('cart.order-type'), [
            'order_type' => 'takeaway',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSame('takeaway', session('order_type'));
    }

    public function test_dine_in_is_rejected_when_canteen_is_full(): void
    {
        CanteenStatus::current()->update(['status' => 'penuh']);

        $response = $this->from(route('cart.index'))->patch(route('cart.order-type'), [
            'order_type' => 'dine_in',
        ]);

        $response->assertRedirect(route('cart.index'));
        $response->assertSessionHas('error');
        $this->assertNull(session('order_type'));
    }

    public function test_dine_in_selection_is_cleared_when_canteen_becomes_full(): void
    {
        $this->withSession(['order_type' => 'dine_in']);
        CanteenStatus::current()->update(['status' => 'penuh']);

        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSessionMissing('order_type');
    }

    public function test_admin_dashboard_banner_has_store_link_without_manage_menu_link(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('data-testid="banner-lihat-toko"', false)
            ->assertSee('Lihat Toko')
            ->assertDontSee('data-testid="banner-kelola-menu"', false)
            ->assertSee(route('admin.menus.index'), false);
    }

    public function test_low_stock_rows_link_to_menu_edit_page(): void
    {
        $admin = $this->makeAdmin();
        $menu = $this->attachItem($this->makeOrder(), stok: 3);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('Stok Menipis')
            ->assertDontSee('Lihat semua')
            ->assertSee(route('admin.menus.edit', $menu), false)
            ->assertSee($menu->nama);
    }

    public function test_active_orders_card_uses_admin_active_queue_count(): void
    {
        $admin = $this->makeAdmin();

        $this->makeOrder([
            'payment_method' => 'cod',
            'payment_status' => 'cod_pending',
            'order_status' => 'baru',
        ]);
        $this->makeOrder([
            'payment_method' => 'online',
            'payment_status' => 'paid',
            'order_status' => 'siap_diambil',
        ]);
        $this->makeOrder([
            'payment_method' => 'online',
            'payment_status' => 'pending',
            'order_status' => 'baru',
        ]);
        $this->makeOrder([
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'order_status' => 'selesai',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('Pesanan aktif')
            ->assertSee('>2</p>', false)
            ->assertSee(route('admin.orders.index', ['status' => 'aktif']), false);
    }

    public function test_canteen_status_renders_single_switch_with_current_state(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('role="switch"', false)
            ->assertSee('aria-checked="false"', false)
            ->assertSee(route('admin.canteen-status.update'), false)
            ->assertSee('Set penuh')
            ->assertDontSee('Set Tidak Penuh');
    }

    public function test_admin_layout_renders_account_dropdown_without_standalone_logout_button(): void
    {
        $admin = User::factory()->create([
            'name' => 'Admin Kantin',
            'role' => 'admin',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('aria-haspopup="menu"', false)
            ->assertSee(':aria-expanded="open.toString()"', false)
            ->assertSee('@click.outside', false)
            ->assertSee('@keydown.escape', false)
            ->assertSee('AK', false)
            ->assertSee('Administrator')
            ->assertSee(route('profile.edit'), false)
            ->assertSee('Profil')
            ->assertSee(route('logout'), false)
            ->assertSee('Keluar');

        $this->assertSame(1, substr_count($response->getContent(), 'Keluar'));
    }

    public function test_shop_layout_renders_account_dropdown_for_authenticated_customer(): void
    {
        $customer = User::factory()->create([
            'name' => 'Budi Pelanggan',
            'email' => 'budi@example.com',
        ]);

        $response = $this->actingAs($customer)->get(route('catalog'));

        $response
            ->assertOk()
            ->assertSee('aria-haspopup="menu"', false)
            ->assertSee('BP', false)
            ->assertSee('budi@example.com')
            ->assertSee(route('profile.edit'), false)
            ->assertSee('Pesanan Saya')
            ->assertSee('Keranjang')
            ->assertSee(route('logout'), false)
            ->assertSee('Keluar');

        $this->assertSame(1, substr_count($response->getContent(), 'Keluar'));
    }

    public function test_shop_layout_keeps_guest_actions_without_account_dropdown(): void
    {
        $response = $this->get(route('catalog'));

        $response
            ->assertOk()
            ->assertDontSee('aria-haspopup="menu"', false)
            ->assertSee('Masuk')
            ->assertSee('Daftar')
            ->assertDontSee('Keluar');
    }
}
