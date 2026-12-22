<?php

namespace App\Services\CycleTime;

use App\Models\SensorSummary;
use App\Models\SensorHistory;
use Carbon\Carbon;

/**
 * Data scatter chart & tabel summary per jam kerja.
 */
class SummaryService
{
    /**
     * Titik scatter dari query sensor_histories: x = time, y = duration.
     */
    public function getScatterData($query, $pattern = null)
    {
        $posLabels = $pattern?->posLabels() ?? [];

        // Semua record (termasuk > except_time); disaring di chart sesuai tombol filter data
        return $query->whereNotNull('duration')
            ->orderBy('time')
            ->get()
            ->map(fn($h) => [
                'x'      => $h->time ? Carbon::parse($h->time)->format('H:i:s') : null,
                'y'      => (float) $h->duration,
                'status' => $h->status,
                'sensor' => $h->sensor?->name,
                'pos'    => $posLabels[$h->sensor_id] ?? $h->sensor?->name,
            ]);
    }

    /**
     * Max / avg / min per POS per jam kerja dari query sensor_summaries.
     */
    public function getSummaryData($query, $sensors, $pattern = null)
    {
        $sensorNames = $sensors->pluck('name', 'id');
        $posLabels   = $pattern?->posLabels() ?? [];

        return $query->get()
            // 1. Hanya sensor milik pattern
            ->when($posLabels, fn ($rows) => $rows->filter(fn ($row) => isset($posLabels[$row->sensor_id])))
            // 2. Group per sensor
            ->groupBy('sensor_id')
            ->map(function ($rows) use ($sensorNames, $posLabels) {

                $sensorId   = $rows->first()->sensor_id;
                $sensorName = $sensorNames[$sensorId] ?? 'Unknown';

                $jamData = [];

                // 3. Susun data per jam kerja (key = hour_number)
                foreach ($rows as $row) {
                    if ($row->average === null) continue;   // jam tanpa data OK → skip

                    $jamIndex = $row->workHour
                        ? $row->workHour->hour_number
                        : $row->work_hour_id;

                    $jamData[$jamIndex] = [
                        'max' => round($row->maximal, 2),
                        'avg' => round($row->average, 2),
                        'min' => round($row->minimal, 2),
                    ];
                }

                ksort($jamData);

                return [
                    'sensor_name' => $sensorName,
                    'label'       => $posLabels[$sensorId] ?? $sensorName,
                    'jam'         => $jamData,
                ];
            })
            // 4. Buang POS tanpa data, sort by label POS
            ->filter(fn ($summary) => !empty($summary['jam']))
            ->sortBy('label', SORT_NATURAL)
            ->values();
    }
}
