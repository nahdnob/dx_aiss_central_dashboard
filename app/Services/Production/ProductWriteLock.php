<?php

namespace App\Services\Production;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Lock PER LINE untuk semua proses yang WRITE ke product_ins line tsb
 * (sync in, sync out / FIFO, close WIP) agar tidak jalan bersamaan → cegah deadlock.
 * Line berbeda tidak saling tunggu. Request web hanya read.
 */
class ProductWriteLock
{
    private const KEY = 'product-ins-write';

    /** TTL lock (detik), auto-release jika proses mati. Harus > CALIBRATION_BUDGET + overhead */
    private const TTL = 600;

    /** Batas waktu kalibrasi per line per run (detik), sisanya lanjut di jadwal berikutnya */
    public const CALIBRATION_BUDGET = 40;

    /**
     * Jalankan $callback dengan lock line $lineId. Tunggu maks $waitSeconds
     * (> CALIBRATION_BUDGET agar sync in / out bergantian); masih dipakai → return null (skip).
     */
    public function run(int $lineId, callable $callback, int $waitSeconds = 50): mixed
    {
        try {
            return Cache::lock(self::KEY . ':' . $lineId, self::TTL)->block($waitSeconds, $callback);
        } catch (LockTimeoutException) {
            return null;
        }
    }
}
