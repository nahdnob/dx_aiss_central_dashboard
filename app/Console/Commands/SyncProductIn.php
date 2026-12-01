<?php

namespace App\Console\Commands;

use App\Services\Dashboard\ProductService;
use App\Services\Production\ProductInService;
use App\Services\Production\ProductWriteLock;

use Illuminate\Console\Command;

use Illuminate\Support\Facades\Log;

class SyncProductIn extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sync-product-in';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync Product In data';

    /**
     * Execute the console command.
     */
    public function handle(ProductInService $service, ProductService $products, ProductWriteLock $lock): int {

        Log::info('[PRODUCT-IN][START]', [
            
            'command' => $this->signature,
            'time'    => now()->toDateTimeString(),
        ]);

        try {
            // Semua penulisan product_ins lewat kunci bersama (tidak bentrok dengan sync lain)
            $result = $lock->run(fn () => [
                'processed' => $service->sync(),
                'closed'    => $products->closeFinishedProducts(),
            ]);

            if ($result === null) {
                Log::info('[PRODUCT-IN][SKIPPED] product_ins sedang dipakai proses lain');
                return self::SUCCESS;
            }

            Log::info('[PRODUCT-IN][SUCCESS]', $result);

            return self::SUCCESS;

        } catch (\Throwable $e) {

            Log::error('[PRODUCT-IN][ERROR]', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return self::FAILURE;
        }
    }
}
