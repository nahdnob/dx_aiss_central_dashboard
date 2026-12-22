<?php

namespace App\Services\Production;

use Illuminate\Support\Facades\Cache;

/**
 * Status sync file per line & source (in / out), disimpan di cache.
 *
 * Caught up = file sudah terbaca sampai baris terakhir (kalibrasi selesai).
 * Sedang kalibrasi / belum pernah selesai → belum caught up.
 */
class SyncState
{
    public const IN  = 'in';
    public const OUT = 'out';

    /** Kalibrasi mulai → belum caught up */
    public static function markCalibrating(string $source, int $lineId): void
    {
        Cache::forever(self::key($source, $lineId), false);
    }

    /** Sync selesai sampai baris terakhir */
    public static function markCaughtUp(string $source, int $lineId): void
    {
        Cache::forever(self::key($source, $lineId), true);
    }

    /** Default false jika belum pernah sync */
    public static function isCaughtUp(string $source, int $lineId): bool
    {
        return Cache::get(self::key($source, $lineId), false) === true;
    }

    /** In DAN out line ini sudah caught up */
    public static function isLineCaughtUp(int $lineId): bool
    {
        return self::isCaughtUp(self::IN, $lineId) && self::isCaughtUp(self::OUT, $lineId);
    }

    /**
     * Line sedang kalibrasi (in / out bernilai false). Belum pernah sync (null) → bukan kalibrasi.
     */
    public static function isLineCalibrating(int $lineId): bool
    {
        return Cache::get(self::key(self::IN, $lineId)) === false
            || Cache::get(self::key(self::OUT, $lineId)) === false;
    }

    private static function key(string $source, int $lineId): string
    {
        return "production-sync:caught-up:{$source}:{$lineId}";
    }
}
