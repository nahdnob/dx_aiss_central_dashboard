<?php

namespace App\Console\Commands;

use App\Services\Dashboard\ProductService;
use App\Services\Production\ProductOutService;
use App\Services\Production\ProductWriteLock;

use Illuminate\Console\Command;

use Illuminate\Support\Facades\Log;

class SyncProductOut extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sync-product-out';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync Product Out data';

    /**
     * Execute the console command.
     */
    public function handle(ProductOutService $service, ProductService $products, ProductWriteLock $lock): int {
        
        Log::info('[PRODUCT-OUT][START]', [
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
                Log::info('[PRODUCT-OUT][SKIPPED] product_ins sedang dipakai proses lain');
                return self::SUCCESS;
            }

            Log::info('[PRODUCT-OUT][SUCCESS]', $result);

            return self::SUCCESS;

        } catch (\Throwable $e) {
            Log::error('[PRODUCT-OUT][ERROR]', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return self::FAILURE;
        }
    }
}
