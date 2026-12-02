<?php

namespace App\Services\Sensor;

use App\Models\WorkHour;
use App\Models\PatternHistory;

/**
 * Konteks proses sensor: shift, jam kerja, pattern aktif.
 */
class SensorContextService
{
    /** shift_id dari jam kerja yang mencakup $time */
    public function currentShift(string $time): ?int
    {
        return WorkHour::query()->whereTime('time_start', '<=', $time)
                       ->whereTime('time_end', '>=', $time)
                       ->value('shift_id');
    }

    /** work_hours.id yang mencakup $time */
    public function currentWorkHour(string $time): ?int
    {
        return WorkHour::query()->whereTime('time_start', '<=', $time)
                       ->whereTime('time_end', '>=', $time)
                       ->value('id');
    }

    /** Pattern aktif = pattern_histories terakhir di line ini */
    public function currentPattern(int $lineId): ?int
    {
        return PatternHistory::query()->where('line_id', $lineId)->latest()->value('pattern_id');
    }

    /** Batas shift: awal jam pertama & akhir jam terakhir */
    public function shiftBoundary(int $shift): array
    {
        $first = WorkHour::query()->where('shift_id', $shift)->orderBy('id')->first();
        $last  = WorkHour::query()->where('shift_id', $shift)->orderBy('id','desc')->first();

        return [
            'first_start' => $first->time_start,
            'last_end'    => $last->time_end,
        ];
    }
}
