<?php

use Carbon\Carbon;

/**
 * Tanggal produksi: hari produksi mulai 07:30, jadi sebelum 07:30 masih dihitung hari kemarin.
 */
function production_date(Carbon $now): string
{
    return $now->format('H:i:s') < '07:30:00'
         ? $now->copy()->subDay()->toDateString()
         : $now->toDateString();
}

/**
 * Selisih detik antara 2 waktu (urutan bebas). $halveDuration = true → hasil dibagi 2.
 */
function calculate_duration(bool $halveDuration, string $t1, string $t2): int
{
    $start = Carbon::parse($t1);
    $end   = Carbon::parse($t2);

    // Tukar jika terbalik
    if ($end->lessThan($start)) {
        [$start, $end] = [$end, $start];
    }

    $diff = $start->diffInSeconds($end);

    return $halveDuration ? intval($diff / 2) : $diff;
}
