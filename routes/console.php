<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Webhook Midtrans tidak bisa menjangkau server lokal, jadi status pesanan
// pending yang melewati batas waktu direkonsiliasi setiap menit.
Schedule::command('orders:reconcile-pending')
    ->everyMinute()
    ->withoutOverlapping();
