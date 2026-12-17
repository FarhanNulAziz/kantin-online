<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Checkout dibatasi per akun agar percobaan pembuatan pesanan berulang
        // tidak membanjiri database maupun Midtrans.
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        // Polling status normal berjalan tiap 5 detik (12 permintaan/menit).
        // Batas 60/menit memberi ruang untuk pemeriksaan manual tanpa
        // memutus polling yang wajar.
        RateLimiter::for('order-status', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
