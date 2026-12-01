<?php

namespace App\Services\Production;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Satu kunci bersama untuk semua proses yang MENULIS ke product_ins
 * (sync product-in, sync product-out / FIFO, penutupan WIP), agar tidak pernah
 * berjalan bersamaan dan saling deadlock. Request web hanya membaca.
 */
class ProductWriteLock
{
    private const KEY = 'product-ins-write';

    /** Lama maksimal kunci dipegang (detik); dilepas otomatis bila proses mati. */
    private const TTL = 600;

    /**
     * Jalankan $callback sambil memegang kunci. Menunggu maks $waitSeconds;
     * bila kunci masih dipakai proses lain, return null (dilewati, dicoba lagi di jadwal berikutnya).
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
