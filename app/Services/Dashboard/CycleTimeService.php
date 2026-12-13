<?php

namespace App\Services\Dashboard;

use App\Models\Sensor;
use App\Models\SensorSummary;
use App\Models\Pattern;

use App\Services\Sensor\SensorContextService;

/**
 * Chart cycle time dashboard: avg / max / min per sensor pada shift berjalan.
 */
class CycleTimeService
{
    /**
     * Dependency injection
     */
    public function __construct(
        private SensorContextService $context       // shift, jam kerja & pattern aktif
    ) {}

    /**
     * Entry point: data chart CT untuk line ini.
     */
    public function get(int $lineId){
        // 1. Sensor line, tanggal produksi, batas shift & batas Y chart (UCL)
        $sensors = Sensor::query()->where('line_id', $lineId)->select('id','name')->get();
        $date    = production_date(now());
        $hour    = $this->context->shiftBoundary($this->context->currentShift(now()->format('H:i:s')));
        $maxY    = Pattern::query()->where('id', $this->context->currentPattern($lineId))->value('max_time');

        // 2. Cek data di shift aktif
        $hasData = SensorSummary::query()->where('line_id', $lineId)->whereBetween('created_at', [$date . ' ' . $hour['first_start'], $date . ' ' . $hour['last_end']])->exists();

        // 2.1 Belum ada → pakai tanggal & shift summary terbaru
        if (!$hasData) {
            $latest = SensorSummary::query()->where('line_id', $lineId)->latest('created_at')->first();
            if ($latest) {
                $latestDate = \Carbon\Carbon::parse($latest->created_at);
                $date       = production_date($latestDate);
                $hour       = $this->context->shiftBoundary($this->context->currentShift($latestDate->format('H:i:s')));
            }
        }

        // 3. Agregat summary per sensor (skip sensor tanpa data)
        foreach ($sensors as $sensor) {

            $sensorQuery = SensorSummary::query()->where('line_id', $lineId)
                                        ->whereBetween('created_at', [$date . ' ' . $hour['first_start'], $date . ' ' . $hour['last_end']])
                                        ->where('sensor_id', $sensor->id);
            if ($sensorQuery->exists()) {
                $name[]    = strtoupper($sensor->name);
                $average[] = $sensorQuery->avg('average');
                $max[]     = $sensorQuery->max('maximal');
                $min[]     = $sensorQuery->min('minimal');
            }
        }

        // 4. Return data chart (maxY default 100)
        $results = [
            'sensor'  => $name    ?? [],
            'average' => $average ?? [],
            'max'     => $max     ?? [],
            'min'     => $min     ?? [],
            'maxY'    => $maxY    ?? 100
        ];
        
        return $results;
    }
}