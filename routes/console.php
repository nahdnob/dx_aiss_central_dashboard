<?php

use Illuminate\Foundation\Inspiring;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Default Artisan command
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/* =====================================================================
 |  SCHEDULER (semua tiap menit, overlap lock 10 menit)
 * ===================================================================== */

// 1. Sync product in (pokayoke → product_ins)
Schedule::command('app:sync-product-in')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->runInBackground();

// 2. Sync product out (kanban → product_outs + FIFO)
Schedule::command('app:sync-product-out')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->runInBackground();

// 3. Hitung duration & status sensor_histories
Schedule::command('sensor:complete-data')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->onOneServer()
        ->runInBackground();

// 4. Update sensor_summaries per jam
Schedule::command('sensor:summary-data')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->onOneServer()
        ->runInBackground();
