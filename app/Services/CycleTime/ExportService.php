<?php

namespace App\Services\CycleTime;

use App\Models\SensorHistory;
use App\Models\Pattern;
use App\Models\Shift;

use Carbon\Carbon;

/**
 * Data export log cycle time (CSV & PDF).
 */
class ExportService
{
    /**
     * Dependency injection
     */
    public function __construct(
        protected FilterService $filterService      // time window shift
    ) {}

    /**
     * Log sensor_histories sesuai filter line, pattern, tanggal & shift.
     */
    public function getFilteredLogs($patternId, $date, $shiftId, $lineId = null)
    {
        // 1. Filter line
        $query = SensorHistory::with(['sensor:id,name', 'pattern:id,name'])
            ->when($lineId, fn($q) => $q->where('line_id', $lineId));

        // 2. Filter pattern
        if ($patternId) {
            $query->where('pattern_id', $patternId);
        }

        // 3. Filter time window shift (jika tanggal & shift ada)
        if ($date && $shiftId) {
            $query = $this->filterService->apply($query, $date, $shiftId);
        }

        return $query->orderBy('time')->get();
    }

    /**
     * Mapping nomor POS: [pattern_id][sensor_id] => pos
     */
    public function getPosMapping()
    {
        $patterns = Pattern::with('sensors')->get();

        $map = [];

        foreach ($patterns as $p) {
            foreach ($p->sensors as $s) {
                $map[$p->id][$s->id] = $s->pivot->pos;
            }
        }

        return $map;
    }

    /**
     * Stream file CSV ke browser.
     */
    public function streamCsv($logs, $posMapping, $date)
    {
        // 1. Nama file & header HTTP
        $filename = "CycleTime_Log_" . ($date ?? date('Y-m-d')) . ".csv";

        $headers = [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=$filename",
        ];

        $columns = ['Time', 'Pattern', 'POS', 'Duration (s)', 'Status'];

        // 2. Tulis CSV langsung ke output stream
        $callback = function () use ($logs, $columns, $posMapping) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $columns);

            foreach ($logs as $log) {
                $status = $log->status == 1 ? 'OK' : 'NG';
                $time   = $log->time ? Carbon::parse($log->time)->format('H:i:s') : '-';

                $pos = $posMapping[$log->pattern_id][$log->sensor_id] ?? '-';
                $sensorName = $pos !== '-' ? 'POS ' . $pos : '-';

                fputcsv($file, [
                    $time,
                    $log->pattern?->name ?? '-',
                    $sensorName,
                    $log->duration,
                    $status
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Data laporan PDF: log, pattern, shift, tanggal, mapping POS.
     */
    public function getPdfData($patternId, $date, $shiftId, $lineId = null)
    {
        $logs = $this->getFilteredLogs($patternId, $date, $shiftId, $lineId);
        $pattern = $patternId ? Pattern::query()->find($patternId) : null;
        $shift   = $shiftId ? Shift::query()->find($shiftId) : null;
        $posMapping = $this->getPosMapping();

        return compact('logs', 'pattern', 'shift', 'date', 'posMapping');
    }
}
