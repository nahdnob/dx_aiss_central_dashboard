<?php

namespace App\Services\CycleTime;

use App\Models\Shift;
use App\Models\SensorHistory;
use App\Models\WorkHour;
use Carbon\Carbon;

/**
 * Resolve filter tanggal & shift, serta time window shift / jam kerja.
 *
 * Catatan:
 *  - Shift malam (lewat 00:00) didukung.
 */
class FilterService
{
    /**
     * Resolve tanggal & shift. Return: [date, shiftId, semua shift]
     */
    public function resolve($patternId, $filterDate, $filterShiftId)
    {
        $shifts = Shift::all();

        // 1. Filter dari user → pakai langsung
        if ($filterDate && $filterShiftId) {
            return [$filterDate, $filterShiftId, $shifts];
        }

        // 2. Filter kosong → ikuti history terbaru pattern ini
        $latest = SensorHistory::query()->where('pattern_id', $patternId)
            ->latest('time')
            ->first();

        if ($latest && $latest->time) {
            $time = Carbon::parse($latest->time);
            $timeStr = $time->format('H:i:s');
            $date = $time->format('Y-m-d');

            foreach ($shifts as $s) {
                if ($this->isInShift($timeStr, $s)) {
                    return [$date, $s->id, $shifts];
                }
            }
        }

        // 3. Tanpa history → hari ini, shift pertama
        return [
            Carbon::today()->format('Y-m-d'),
            $shifts->first()?->id,
            $shifts
        ];
    }

    /**
     * Cek $time masuk rentang shift.
     */
    private function isInShift($time, $shift)
    {
        $start = $shift->time_start;
        $end   = $shift->time_end;

        if ($start <= $end) {             // normal: start ≤ t ≤ end
            return $time >= $start && $time <= $end;
        }

        return $time >= $start || $time <= $end;   // lewat 00:00
    }

    /**
     * Filter query dengan time window shift (whereBetween).
     */
    public function apply($query, $date, $shiftId, $column = 'time')
    {
        $window = $this->window($date, $shiftId);
        if (!$window) return $query;      // window tidak valid → tanpa filter

        return $query->whereBetween($column, $window);
    }

    /**
     * Time window jam kerja [start, end]: start jam ke-1 s/d end jam terakhir.
     * Fallback ke window() jika work_hours kosong.
     */
    public function workWindow($date, $shiftId): ?array
    {
        $hours = WorkHour::query()->where('shift_id', $shiftId)->orderBy('hour_number')->get(['time_start', 'time_end']);

        if (!$date || $hours->isEmpty()) {
            return $this->window($date, $shiftId);
        }

        $start = Carbon::parse("$date {$hours->first()->time_start}");
        $end   = Carbon::parse("$date {$hours->last()->time_end}");

        // Lewat 00:00 → end = besok
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }

    /**
     * Time window shift [start, end] pada $date (dari tabel shifts).
     */
    public function window($date, $shiftId): ?array
    {
        $shift = Shift::query()->find($shiftId);
        if (!$shift || !$date) return null;

        $start = Carbon::parse("$date $shift->time_start");
        $end   = Carbon::parse("$date $shift->time_end");

        if ($end->lessThan($start)) {     // lewat 00:00 → end = besok
            $end->addDay();
        }

        return [$start, $end];
    }
}
