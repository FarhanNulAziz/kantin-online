<?php

use App\Http\Controllers\Admin\CanteenStatusController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\MenuController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\MidtransNotificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', [CatalogController::class, 'index'])->name('catalog');

// Notifikasi server-to-server Midtrans: tanpa login dan tanpa CSRF,
// dilindungi verifikasi signature di controller serta throttle.
Route::post('/midtrans/notification', MidtransNotificationController::class)
    ->middleware('throttle:300,1')
    ->name('midtrans.notification');

Route::prefix('cart')->name('cart.')->group(function () {
    Route::get('/', [CartController::class, 'index'])->name('index');
    Route::post('/add/{menu}', [CartController::class, 'add'])->name('add');
    Route::patch('/order-type', [CartController::class, 'updateOrderType'])->name('order-type');
    Route::patch('/note/{menu}', [CartController::class, 'updateNote'])->name('note');
    Route::patch('/{menu}', [CartController::class, 'update'])->name('update');
    Route::delete('/{menu}', [CartController::class, 'remove'])->name('remove');
    Route::delete('/', [CartController::class, 'clear'])->name('clear');
});

Route::get('/dashboard', fn () => request()->user()->isAdmin()
    ? redirect()->route('admin.dashboard')
    : redirect()->route('catalog'))
    ->middleware('auth')
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');

    Route::get('/checkout', [CheckoutController::class, 'show'])->name('checkout.show');
    Route::post('/checkout', [CheckoutController::class, 'store'])
        ->middleware('throttle:checkout')
        ->name('checkout.store');
    Route::post('/orders/{order}/pay', [PaymentController::class, 'pay'])->name('orders.pay');
    Route::post('/orders/{order}/change-method', [PaymentController::class, 'changeMethod'])
        ->middleware('throttle:10,1')
        ->name('orders.change-method');
    Route::get('/orders/{order}/status', [OrderController::class, 'status'])
        ->middleware('throttle:order-status')
        ->name('orders.status');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
});

require __DIR__.'/auth.php';

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::patch('canteen-status', [CanteenStatusController::class, 'update'])->name('canteen-status.update');

    Route::resource('menus', MenuController::class)->except('show');
    Route::patch('menus/{menu}/toggle', [MenuController::class, 'toggle'])->name('menus.toggle');

    Route::get('orders/poll', [AdminOrderController::class, 'poll'])->name('orders.poll');
    Route::get('orders', [AdminOrderController::class, 'index'])->name('orders.index');
    Route::get('orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
    Route::patch('orders/{order}/status', [AdminOrderController::class, 'updateStatus'])
        ->name('orders.status.update');
    Route::patch('orders/{order}/cancel', [AdminOrderController::class, 'cancel'])
        ->name('orders.cancel');
    Route::patch('orders/{order}/confirm-cod', [AdminOrderController::class, 'confirmCod'])
        ->name('orders.confirm-cod');
});
