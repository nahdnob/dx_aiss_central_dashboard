<?php

namespace App\Services\Sensor;

use App\Models\WorkHour;
use App\Models\PatternHistory;
use Carbon\Carbon;

/**
 * Resolve konteks proses sensor: shift, jam kerja, pattern aktif & rentang shift.
 *
 * Catatan:
 *  - Jam kerja & shift lewat 00:00 (mis. 23:00–00:30, 20:00–07:30) didukung.
 */
class SensorContextService
{
    /** Jam kerja yang mencakup $time (H:i:s), termasuk lewat 00:00 */
    public function workHourAt(string $time): ?WorkHour
    {
        return WorkHour::query()
            ->where(function ($q) use ($time) {
                // normal: start ≤ t ≤ end
                $q->where(function ($n) use ($time) {
                    $n->whereColumn('time_start', '<=', 'time_end')
                      ->whereTime('time_start', '<=', $time)
                      ->whereTime('time_end', '>=', $time);
                })
                // lewat 00:00: t ≥ start ATAU t ≤ end
                ->orWhere(function ($m) use ($time) {
                    $m->whereColumn('time_start', '>', 'time_end')
                      ->where(function ($o) use ($time) {
                          $o->whereTime('time_start', '<=', $time)
                            ->orWhereTime('time_end', '>=', $time);
                      });
                });
            })
            ->orderBy('id')
            ->first();
    }

    /** shift_id dari jam kerja aktif */
    public function currentShift(string $time): ?int
    {
        return $this->workHourAt($time)?->shift_id;
    }

    /** work_hours.id dari jam kerja aktif */
    public function currentWorkHour(string $time): ?int
    {
        return $this->workHourAt($time)?->id;
    }

    /** Pattern aktif = pattern_histories terbaru di line ini */
    public function currentPattern(int $lineId): ?int
    {
        return PatternHistory::query()->where('line_id', $lineId)->latest()->value('pattern_id');
    }

    /** Batas shift (H:i:s): start jam kerja pertama & end jam kerja terakhir */
    public function shiftBoundary(int $shift): array
    {
        $first = WorkHour::query()->where('shift_id', $shift)->orderBy('id')->first();
        $last  = WorkHour::query()->where('shift_id', $shift)->orderBy('id', 'desc')->first();

        return [
            'first_start' => $first->time_start,
            'last_end'    => $last->time_end,
        ];
    }

    /**
     * Rentang datetime shift yang berjalan pada $now.
     * Contoh shift 20:00–07:30 mulai 6 Des → [06 20:00, 07 07:30],
     * baik $now sebelum maupun sesudah 00:00.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function shiftWindow(int $shift, Carbon $now): array
    {
        $b = $this->shiftBoundary($shift);

        $start = Carbon::parse($now->toDateString().' '.$b['first_start']);
        $end   = Carbon::parse($now->toDateString().' '.$b['last_end']);

        if ($end->lessThanOrEqualTo($start)) {
            // shift lewat 00:00
            if ($now->format('H:i:s') < $b['first_start']) {
                $start->subDay();   // sudah lewat 00:00 → start = kemarin
            } else {
                $end->addDay();     // belum lewat 00:00 → end = besok
            }
        }

        return [$start, $end];
    }
}
