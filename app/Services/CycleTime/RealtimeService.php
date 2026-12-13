<?php

namespace App\Services\CycleTime;

use App\Models\SensorHistory;
use App\Models\SensorSummary;
use Carbon\Carbon;

/**
 * Data mode LIVE cycle time (hari ini).
 */
class RealtimeService
{
    /**
     * sensor_summaries hari ini, order by jam kerja → sensor.
     */
    public function getTodaySummary($patternId, $lineId = null)
    {
        return SensorSummary::with('sensor:id,name', 'workHour:id,hour_number,time_start,time_end')
            ->whereDate('created_at', Carbon::today())
            ->when($lineId, fn($q) => $q->where('line_id', $lineId))
            ->when($patternId, fn($q) => $q->where('pattern_id', $patternId))
            ->orderBy('work_hour_id')
            ->orderBy('sensor_id')
            ->get();
    }

    /**
     * Avg CT per POS dari summary hari ini (abaikan null / 0).
     */
    public function calculateRealtime($pattern, $summary)
    {
        if (!$pattern) return [];         // tanpa pattern → kosong

        return $pattern->sensors->map(function ($sensor) use ($summary) {

            // Avg valid sensor ini
            $valid = $summary->where('sensor_id', $sensor->id)
                ->pluck('average')
                ->filter(fn($v) => !is_null($v) && $v > 0);

            return [
                'sensor_id'   => $sensor->id,
                'sensor_name' => $sensor->name,
                'pos'         => (int) $sensor->pivot->pos,
                'label'       => 'POS ' . $sensor->pivot->pos,
                'duration'    => $valid->isNotEmpty() ? round($valid->avg(), 2) : 0,
                'time'        => now()->format('H:i:s'),
            ];
        })->sortBy('pos')->values();
    }

    /**
     * Log history terbaru & total record hari produksi berjalan (shift 1 + 2).
     */
    public function getRecentActivity($pattern, $lineId, int $limit = 5): array
    {
        // 1. Rentang hari produksi: 07:30 s/d 07:30 besok
        $start = Carbon::parse(production_date(now()) . ' 07:30:00');
        $end   = $start->copy()->addDay();

        // 2. Base query (hanya record di atas except_time)
        $query = SensorHistory::query()->where('line_id', $lineId)
            ->when($pattern, fn ($q) => $q->where('pattern_id', $pattern->id))
            ->whereBetween('time', [$start, $end])
            ->aboveExceptTime();

        $posLabels = $pattern?->posLabels() ?? [];

        // 3. $limit log terbaru & label POS
        $logs = (clone $query)
            ->with('sensor:id,name')
            ->latest('time')
            ->limit($limit)
            ->get()
            ->each(fn ($log) => $log->pos_label = $posLabels[$log->sensor_id] ?? $log->sensor?->name);

        return [
            'logs'  => $logs,
            'total' => $query->count(),
        ];
    }
}
