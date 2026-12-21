<?php

namespace App\Services\Dashboard;

use App\Models\LinePerformance;

/**
 * Data chart line performance (OEE) 3 bulan terakhir per line.
 */
class LinePerformanceService
{
    public function get(?int $lineId): array
    {
        // 1. 3 bulan terakhir line ini (belum pilih line → kosong), lalu dibalik → urut lama ke baru
        $linePerformances = LinePerformance::query()->where('line_id', $lineId ?? 0)
                                           ->orderBy('year', 'desc')
                                           ->orderByRaw("FIELD(month,'January','February','March','April','May','June','July','August','September','October','November','December') DESC")
                                           ->take(3)
                                           ->get()
                                           ->reverse()
                                           ->values();

        // 2. Label sumbu X, mis. "Jan 26"
        $labels = $linePerformances->map(function ($item) {
            return substr($item->month, 0, 3) . ' ' . substr($item->year, -2);
        });

        $actual = $linePerformances->pluck('actual');
        $target = $linePerformances->pluck('target');

        // 3. Stack chart: minus OEE = target - actual, allowed time = sisa sampai 100%
        $minusOee = $target->map(function ($t, $i) use ($actual) {
            return max($t - $actual[$i], 0);
        });

        $allowedTime = $actual->map(function ($a, $i) use ($minusOee) {
            return max(100 - ($a + $minusOee[$i]), 0);
        });

        return [
            'linePerformances' => $linePerformances,
            'labels'           => $labels,
            'actual'           => $actual,
            'target'           => $target,
            'minusOee'         => $minusOee,
            'allowedTime'      => $allowedTime,
        ];
    }
}