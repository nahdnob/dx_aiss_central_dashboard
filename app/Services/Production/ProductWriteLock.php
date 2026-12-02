<?php

namespace App\Services\Production;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Shared lock untuk semua proses yang WRITE ke product_ins
 * (sync in, sync out / FIFO, close WIP) agar tidak jalan bersamaan → cegah deadlock.
 * Request web hanya read.
 */
class ProductWriteLock
{
    private const KEY = 'product-ins-write';

    /** TTL lock (detik), auto-release jika proses mati */
    private const TTL = 600;

    /**
     * Jalankan $callback dengan lock. Tunggu maks $waitSeconds;
     * masih dipakai → return null (skip, dicoba di jadwal berikutnya).
     */
    public function run(callable $callback, int $waitSeconds = 50): mixed
    {
        try {
            return Cache::lock(self::KEY, self::TTL)->block($waitSeconds, $callback);
        } catch (LockTimeoutException) {
            return null;
        }
    }
}
