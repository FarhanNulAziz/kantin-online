<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\PaymentStatusSynchronizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function show(Request $request, Order $order): View
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $order->load(['items.menu']);

        $latestPayment = $order->payments()->latest('id')->first();

        return view('orders.show', compact('order', 'latestPayment'));
    }

    public function status(
        Request $request,
        Order $order,
        PaymentStatusSynchronizer $synchronizer,
    ): JsonResponse {
        abort_unless($order->user_id === $request->user()->id, 403);

        // Sinkronisasi cadangan saat webhook tidak sampai ke server lokal.
        // Hanya berjalan untuk pesanan yang masih pending dan dibatasi cooldown
        // per pesanan di dalam service.
        $synchronizer->sync($order);

        $order->refresh();

        return response()->json([
            'payment_status' => $order->payment_status,
            'order_status' => $order->order_status,
            'label_pembayaran' => $order->paymentStatusLabel(),
        ]);
    }
}
