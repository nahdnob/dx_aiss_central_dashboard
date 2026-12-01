<?php

namespace App\Services\CycleTime;

use App\Models\Shift;
use App\Models\SensorHistory;
use App\Models\WorkHour;
use Carbon\Carbon;

class FilterService
{
    public function resolve($patternId, $filterDate, $filterShiftId)
    {
        $shifts = Shift::all();

        if ($filterDate && $filterShiftId) {
            return [$filterDate, $filterShiftId, $shifts];
        }

        $latest = SensorHistory::where('pattern_id', $patternId)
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

        return [
            Carbon::today()->format('Y-m-d'),
            $shifts->first()?->id,
            $shifts
        ];
    }

    private function isInShift($time, $shift)
    {
        $start = $shift->time_start;
        $end   = $shift->time_end;

        if ($start <= $end) {
            return $time >= $start && $time <= $end;
        }

        return $time >= $start || $time <= $end;
    }

    public function apply($query, $date, $shiftId, $column = 'time')
    {
        $window = $this->window($date, $shiftId);
        if (!$window) return $query;

        return $query->whereBetween($column, $window);
    }

    /**
     * Rentang jam kerja [start, end] sebuah shift: dari awal jam ke-1 sampai akhir jam terakhir
     * (tabel work_hours). Fallback ke rentang shift bila shift belum punya jam kerja.
     */
    public function workWindow($date, $shiftId): ?array
    {
        $hours = WorkHour::where('shift_id', $shiftId)->orderBy('hour_number')->get(['time_start', 'time_end']);

        if (!$date || $hours->isEmpty()) {
            return $this->window($date, $shiftId);
        }

        $start = Carbon::parse("$date {$hours->first()->time_start}");
        $end   = Carbon::parse("$date {$hours->last()->time_end}");

        // Shift malam: jam kerja terakhir jatuh di hari berikutnya
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }

    /**
     * Rentang waktu [start, end] sebuah shift pada tanggal tertentu (shift malam lewat tengah malam).
     */
    public function window($date, $shiftId): ?array
    {
        $shift = Shift::find($shiftId);
        if (!$shift || !$date) return null;

        $start = Carbon::parse("$date $shift->time_start");
        $end   = Carbon::parse("$date $shift->time_end");

        if ($end->lessThan($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }
}