<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderStatusManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrderController extends Controller
{
    private const FILTERS = [
        'aktif',
        'baru',
        'diproses',
        'siap_diambil',
        'selesai',
        'dibatalkan',
        'semua',
    ];

    public function index(Request $request): View
    {
        $filter = (string) $request->query('status', 'aktif');

        if (! in_array($filter, self::FILTERS, true)) {
            $filter = 'aktif';
        }

        $orders = Order::query()
            ->with('user')
            ->withCount('items')
            ->when($filter === 'aktif', fn ($query) => $query->activeQueue())
            ->when(
                ! in_array($filter, ['aktif', 'semua'], true),
                fn ($query) => $query->where('order_status', $filter)
            )
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.orders.index', [
            'orders' => $orders,
            'filter' => $filter,
            'activeCount' => Order::query()->activeQueue()->count(),
            'latestActiveId' => (int) Order::query()->activeQueue()->max('id'),
        ]);
    }

    public function show(Order $order, OrderStatusManager $manager): View
    {
        $order->load(['user', 'items.menu']);

        return view('admin.orders.show', [
            'order' => $order,
            'nextStatus' => $manager->nextStatus($order),
            'canAdvance' => $manager->canAdvance($order),
            'canCancel' => $manager->canCancel($order),
            'canConfirmCod' => $manager->canConfirmCod($order),
        ]);
    }

    public function poll(): JsonResponse
    {
        $orders = Order::query()
            ->activeQueue()
            ->with('user')
            ->latest('id')
            ->take(5)
            ->get();

        return response()->json([
            'count' => Order::query()->activeQueue()->count(),
            'latest_id' => (int) $orders->max('id'),
            'orders' => $orders->map(fn (Order $order): array => [
                'id' => $order->id,
                'nomor' => '#'.str_pad((string) $order->id, 5, '0', STR_PAD_LEFT),
                'pelanggan' => $order->user?->name,
                'order_status' => $order->order_status,
                'label_status_pesanan' => $order->orderStatusLabel(),
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'total_harga' => $order->total_harga,
                'created_at' => $order->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function updateStatus(
        Request $request,
        Order $order,
        OrderStatusManager $manager,
    ): RedirectResponse {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:diproses,siap_diambil,selesai'],
        ]);

        $updated = $manager->advance($order, $data['status']);

        return back()->with(
            'success',
            'Status pesanan '.$this->orderNumber($updated).' diperbarui menjadi '
                .$updated->orderStatusLabel().'.'
        );
    }

    public function cancel(Order $order, OrderStatusManager $manager): RedirectResponse
    {
        $manager->cancel($order);

        return back()->with(
            'success',
            'Pesanan '.$this->orderNumber($order).' dibatalkan dan stok menu dikembalikan.'
        );
    }

    public function confirmCod(Order $order, OrderStatusManager $manager): RedirectResponse
    {
        $manager->confirmCodPayment($order);

        return back()->with(
            'success',
            'Pembayaran COD pesanan '.$this->orderNumber($order).' ditandai lunas.'
        );
    }

    private function orderNumber(Order $order): string
    {
        return '#'.str_pad((string) $order->id, 5, '0', STR_PAD_LEFT);
    }
}
