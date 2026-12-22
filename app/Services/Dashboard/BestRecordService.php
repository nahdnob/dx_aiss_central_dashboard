<?php

namespace App\Services\Dashboard;

use Carbon\Carbon;

use App\Models\Ncd;

/**
 * Best record per line: jumlah hari kerja tanpa NCD sejak NCD terakhir line tsb.
 */
class BestRecordService
{
    public function get(?int $lineId): array
    {
        // 1. Belum pilih line → kosong
        if (!$lineId) {
            return ['dates' => collect(), 'last_day' => null, 'day_count' => null];
        }

        // 2. Semua tanggal NCD & NCD terakhir line ini
        $dates   = Ncd::query()->where('line_id', $lineId)->orderBy('date', 'desc')->pluck('date');
        $lastDay = $dates->first();

        // 3. Belum ada NCD → tidak ada titik awal hitungan
        if (!$lastDay) {
            return ['dates' => $dates, 'last_day' => null, 'day_count' => null];
        }

        $lastDay = Carbon::parse($lastDay);
        $today   = Carbon::now();

        // 4. Selisih hari kerja (Senin–Jumat) s/d hari ini
        $daysDifference = $lastDay->diffInWeekdays($today);

        return [
            'dates'     => $dates,
            'last_day'  => $lastDay,
            'day_count' => (int) $daysDifference,
        ];
    }
}