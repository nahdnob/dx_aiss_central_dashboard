<?php

namespace App\Console\Commands;

use App\Services\Dashboard\ProductService;
use App\Services\Production\ProductInService;
use App\Services\Production\ProductWriteLock;

use Illuminate\Console\Command;

use Illuminate\Support\Facades\Log;

/**
 * Sync product in dari file pokayoke + tutup WIP selesai. Jadwal: tiap menit.
 */
class SyncProductIn extends Command
{
    protected $signature = 'app:sync-product-in';

    protected $description = 'Sync Product In data';

    public function handle(ProductInService $service, ProductService $products, ProductWriteLock $lock): int {

        Log::info('[PRODUCT-IN][START]', [

            'command' => $this->signature,
            'time'    => now()->toDateTimeString(),
        ]);

        try {
            $result = [];

            foreach ($service->lines() as $line) {

                // 1. Sync + close WIP di dalam write lock product_ins line ini (line lain tidak ikut tunggu)
                $lineResult = $lock->run($line->id, fn () => [
                    'processed' => $service->syncLine($line),
                    'closed'    => $products->closeFinishedProducts($line->id),
                ]);

                // 2. Lock line dipakai proses lain → skip line ini, coba lagi menit berikutnya
                if ($lineResult === null) {
                    Log::info('[PRODUCT-IN][SKIPPED] product_ins sedang dipakai proses lain', ['line_id' => $line->id]);
                    continue;
                }

                $result[$line->id] = $lineResult;
            }

            Log::info('[PRODUCT-IN][SUCCESS]', $result);

            return self::SUCCESS;

        } catch (\Throwable $e) {

            // 3. Error → log
            Log::error('[PRODUCT-IN][ERROR]', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return self::FAILURE;
        }
    }
}
