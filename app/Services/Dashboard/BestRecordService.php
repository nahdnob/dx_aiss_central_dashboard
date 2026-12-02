<?php

namespace App\Services\Dashboard;

use Carbon\Carbon;

use App\Models\Ncd;

/**
 * Best record: jumlah hari kerja tanpa NCD sejak NCD terakhir.
 */
class BestRecordService
{
    public function get(): array
    {
        // 1. Semua tanggal NCD & NCD terakhir
        $dates   = Ncd::query()->pluck('date');
        $lastDay = Ncd::query()->orderBy('date', 'desc')->value('date');

        $lastDay = Carbon::parse($lastDay);
        $today   = Carbon::now();

        // 2. Selisih hari kerja (Senin–Jumat) s/d hari ini
        $daysDifference = $lastDay->diffInWeekdays($today);

        return [
            'dates'     => $dates,
            'last_day'  => $lastDay,
            'day_count' => (int) $daysDifference,
        ];
    }
}