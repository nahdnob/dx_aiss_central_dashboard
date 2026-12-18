<?php

namespace App\Console\Commands;

use App\Services\Dashboard\ProductService;
use App\Services\Production\ProductOutService;
use App\Services\Production\ProductWriteLock;

use Illuminate\Console\Command;

use Illuminate\Support\Facades\Log;

/**
 * Sync product out dari file kanban (+ FIFO) + tutup WIP selesai. Jadwal: tiap menit.
 */
class SyncProductOut extends Command
{
    protected $signature = 'app:sync-product-out';

    protected $description = 'Sync Product Out data';

    public function handle(ProductOutService $service, ProductService $products, ProductWriteLock $lock): int {

        Log::info('[PRODUCT-OUT][START]', [
            'command' => $this->signature,
            'time'    => now()->toDateTimeString(),
        ]);

        try {
            $result = [];

            foreach ($service->lines() as $line) {

                // 1. Sync + close WIP di dalam write lock product_ins line ini (line lain tidak ikut tunggu)
                $lineResult = $lock->run($line->id, fn () => [
                    'processed' => $service->sync($line),
                    'closed'    => $products->closeFinishedProducts($line->id),
                ]);

                // 2. Lock line dipakai proses lain → skip line ini, coba lagi menit berikutnya
                if ($lineResult === null) {
                    Log::info('[PRODUCT-OUT][SKIPPED] product_ins sedang dipakai proses lain', ['line_id' => $line->id]);
                    continue;
                }

                $result[$line->id] = $lineResult;
            }

            Log::info('[PRODUCT-OUT][SUCCESS]', $result);

            return self::SUCCESS;

        } catch (\Throwable $e) {
            // 3. Error → log
            Log::error('[PRODUCT-OUT][ERROR]', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return self::FAILURE;
        }
    }
}
