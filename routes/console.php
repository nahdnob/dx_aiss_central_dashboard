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

// 1–2. Sync product in (pokayoke → product_ins) LALU product out (kanban → product_outs + FIFO).
//      Satu proses berurutan, bukan dua jadwal paralel: keduanya menulis product_ins dan
//      saling deadlock bila jalan bersamaan (lihat App\Console\Commands\SyncProduction).
Schedule::command('app:sync-production')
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
