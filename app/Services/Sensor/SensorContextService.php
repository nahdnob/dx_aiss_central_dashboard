<?php

namespace App\Services\Sensor;

use App\Models\WorkHour;
use App\Models\PatternHistory;
use Carbon\Carbon;

/**
 * Konteks proses sensor: shift, jam kerja, pattern aktif.
 */
class SensorContextService
{
    /** shift_id dari jam kerja yang mencakup $time */
    public function currentShift(string $time): ?int
    {
        return $this->workHourAt($time)?->shift_id;
    }

    /** work_hours.id yang mencakup $time */
    public function currentWorkHour(string $time): ?int
    {
        return $this->workHourAt($time)?->id;
    }

    /**
     * Jam kerja yang mencakup $time (H:i:s), termasuk jam yang melewati tengah malam (mis. 23:00–00:30).
     */
    private function workHourAt(string $time): ?WorkHour
    {
        return WorkHour::query()
            ->where(function ($q) use ($time) {
                // 1. Jam biasa: start <= time <= end
                $q->where(fn ($q) => $q->whereColumn('time_start', '<=', 'time_end')
                        ->whereTime('time_start', '<=', $time)
                        ->whereTime('time_end', '>=', $time))
                  // 2. Lewat tengah malam: time >= start ATAU time <= end
                  ->orWhere(fn ($q) => $q->whereColumn('time_start', '>', 'time_end')
                        ->where(fn ($q) => $q->whereTime('time_start', '<=', $time)
                            ->orWhereTime('time_end', '>=', $time)));
            })
            ->orderBy('id')
            ->first(['id', 'shift_id']);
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

    /**
     * Rentang jam kerja shift yang sedang berjalan pada $at: [awal, akhir].
     * Shift malam (mis. 20:00–07:30): bila $at sebelum jam mulai shift, berarti sudah lewat
     * tengah malam dan shift dimulai kemarin; akhir shift jatuh di hari berikutnya dari awalnya.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function shiftWindow(int $shift, Carbon $at): array
    {
        $boundary = $this->shiftBoundary($shift);

        // 1. Awal shift: hari ini, atau kemarin bila sudah lewat tengah malam
        $start = Carbon::parse($at->toDateString() . ' ' . $boundary['first_start']);
        if ($at->lessThan($start)) {
            $start->subDay();
        }

        // 2. Akhir shift: di hari yang sama dengan awal, atau besoknya bila melewati tengah malam
        $end = Carbon::parse($start->toDateString() . ' ' . $boundary['last_end']);
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }
}
