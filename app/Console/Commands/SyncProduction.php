<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Sync produksi berurutan: product in dulu, baru product out (FIFO). Jadwal: tiap menit.
 *
 * Kenapa tidak dua jadwal paralel: query bulk di product_ins (mis. tandai is_processed)
 * bisa memakai index product_out_id yang tidak memuat line_id, sehingga MySQL mengunci
 * baris semua line. Lock per line (ProductWriteLock) tidak mencegahnya, dan sync in & out
 * yang jalan bersamaan saling deadlock. Dalam satu proses tidak ada tulis paralel.
 */
class SyncProduction extends Command
{
    protected $signature = 'app:sync-production';

    protected $description = 'Sync product in lalu product out secara berurutan';

    public function handle(): int
    {
        // 1. Product in dulu supaya FIFO product out melihat data masuk terbaru
        $in = $this->call('app:sync-product-in');

        // 2. Product out tetap jalan walau product in gagal (data kanban tidak ikut tertahan)
        $out = $this->call('app:sync-product-out');

        return $in === self::SUCCESS && $out === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }
}
