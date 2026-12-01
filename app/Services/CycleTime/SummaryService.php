<?php

namespace App\Services\CycleTime;

use App\Models\SensorSummary;
use App\Models\SensorHistory;
use Carbon\Carbon;

class SummaryService
{
    public function getScatterData($query, $pattern = null)
    {
        $posLabels = $pattern?->posLabels() ?? [];

        // Semua pembacaan ditampilkan (termasuk di bawah except_time) agar titik < LCL terlihat di scatter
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

    public function getSummaryData($query, $sensors, $pattern = null)
    {
        $sensorNames = $sensors->pluck('name', 'id');
        $posLabels   = $pattern?->posLabels() ?? [];

        return $query->get()
            // Hanya sensor yang terdaftar di pattern (abaikan baris summary sensor lain)
            ->when($posLabels, fn ($rows) => $rows->filter(fn ($row) => isset($posLabels[$row->sensor_id])))
            ->groupBy('sensor_id')
            ->map(function ($rows) use ($sensorNames, $posLabels) {

                $sensorId   = $rows->first()->sensor_id;
                $sensorName = $sensorNames[$sensorId] ?? 'Unknown';

                $jamData = [];

                foreach ($rows as $row) {
                    // Jam tanpa data (belum ada pembacaan normal) tidak ditampilkan
                    if ($row->average === null) continue;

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
            // POS tanpa data sama sekali tidak ditampilkan
            ->filter(fn ($summary) => !empty($summary['jam']))
            ->sortBy('label', SORT_NATURAL)
            ->values();
    }
}