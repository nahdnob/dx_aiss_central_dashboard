<?php

namespace App\Services\CycleTime;

use App\Models\Shift;
use App\Models\SensorHistory;
use App\Models\WorkHour;
use Carbon\Carbon;

/**
 * Filter tanggal & shift, serta time window shift.
 */
class FilterService
{
    /**
     * Tentukan tanggal & shift. Return: [date, shiftId, semua shift]
     */
    public function resolve($patternId, $filterDate, $filterShiftId)
    {
        $shifts = Shift::all();

        // 1. Filter diisi user → pakai langsung
        if ($filterDate && $filterShiftId) {
            return [$filterDate, $filterShiftId, $shifts];
        }

        // 2. Kosong → ambil dari data sensor terakhir pattern ini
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

        // 3. Tidak ada data → hari ini, shift pertama
        return [
            Carbon::today()->format('Y-m-d'),
            $shifts->first()?->id,
            $shifts
        ];
    }

    /**
     * Cek jam masuk rentang shift (support shift lewat tengah malam).
     */
    private function isInShift($time, $shift)
    {
        $start = $shift->time_start;
        $end   = $shift->time_end;

        if ($start <= $end) {
            return $time >= $start && $time <= $end;
        }

        return $time >= $start || $time <= $end;
    }

    /**
     * Tambahkan whereBetween time window shift ke query.
     */
    public function apply($query, $date, $shiftId, $column = 'time')
    {
        $window = $this->window($date, $shiftId);
        if (!$window) return $query;

        return $query->whereBetween($column, $window);
    }

    /**
     * Time window jam kerja [start, end]: awal jam ke-1 s/d akhir jam terakhir (work_hours).
     * Fallback ke window shift jika belum ada work_hours.
     */
    public function workWindow($date, $shiftId): ?array
    {
        $hours = WorkHour::query()->where('shift_id', $shiftId)->orderBy('hour_number')->get(['time_start', 'time_end']);

        if (!$date || $hours->isEmpty()) {
            return $this->window($date, $shiftId);
        }

        $start = Carbon::parse("$date {$hours->first()->time_start}");
        $end   = Carbon::parse("$date {$hours->last()->time_end}");

        // Shift malam: jam terakhir jatuh di hari berikutnya
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }

    /**
     * Time window shift [start, end] pada tanggal tertentu (shift malam lewat tengah malam).
     */
    public function window($date, $shiftId): ?array
    {
        $shift = Shift::query()->find($shiftId);
        if (!$shift || !$date) return null;

        $start = Carbon::parse("$date $shift->time_start");
        $end   = Carbon::parse("$date $shift->time_end");

        if ($end->lessThan($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }
}
