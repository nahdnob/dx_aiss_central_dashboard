<?php

namespace App\Services\CycleTime;

use App\Models\Pattern;
use App\Models\ProductIn;
use App\Models\SensorHistory;

/**
 * Analisis CT 1 shift: qty produksi vs CT, normal / abnormal, statistik per POS.
 */
class AnalysisService
{
    public function __construct(private FilterService $filterService) {}

    public function get(?int $lineId, ?Pattern $pattern, $date, $shiftId): array
    {
        // 1. Time window = jam kerja shift (work_hours), dipakai untuk qty & CT agar setara
        $window = $this->filterService->workWindow($date, $shiftId);

        if (!$window || !$pattern) {
            return $this->empty();
        }

        // 2. Parameter pattern
        $posLabels = $pattern->posLabels();               // [sensor_id => 'POS n']
        $posCount  = max(count($posLabels), 1);
        $maxTime   = (float) $pattern->max_time;          // UCL
        $minTime   = (float) $pattern->min_time;          // LCL

        // 3. Agregat sensor_histories per sensor (di atas except_time)
        $perSensor = SensorHistory::query()
            ->where('line_id', $lineId)
            ->where('pattern_id', $pattern->id)
            ->whereBetween('time', $window)
            ->whereNotNull('duration')
            ->aboveExceptTime()
            ->selectRaw('sensor_id')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS normal')
            ->selectRaw('SUM(CASE WHEN duration > ? THEN 1 ELSE 0 END) AS above_ucl', [$maxTime])
            ->selectRaw('SUM(CASE WHEN duration < ? THEN 1 ELSE 0 END) AS below_lcl', [$minTime])
            ->selectRaw('AVG(duration) AS avg')
            ->selectRaw('MIN(duration) AS min')
            ->selectRaw('MAX(duration) AS max')
            ->selectRaw('STDDEV_SAMP(duration) AS std')
            ->groupBy('sensor_id')
            ->get()
            ->keyBy('sensor_id');

        // 4. Statistik per POS (urut POS, termasuk POS tanpa data)
        $positions = $pattern->sensors
            ->sortBy(fn ($s) => (int) $s->pivot->pos)
            ->map(function ($sensor) use ($perSensor, $posLabels, $pattern) {
                $row    = $perSensor->get($sensor->id);
                $total  = (int) ($row->total ?? 0);
                $normal = (int) ($row->normal ?? 0);
                $avg    = $row?->avg !== null ? (float) $row->avg : null;
                $cycle  = max((int) $sensor->pivot->cycle, 1); // pcs per pembacaan

                return [
                    'label'      => $posLabels[$sensor->id] ?? $sensor->name,
                    'sensor'     => $sensor->name,
                    'cycle'      => $cycle,
                    'pcs'        => $total * $cycle,
                    'total'      => $total,
                    'normal'     => $normal,
                    'abnormal'   => $total - $normal,
                    'above_ucl'  => (int) ($row->above_ucl ?? 0),
                    'below_lcl'  => (int) ($row->below_lcl ?? 0),
                    'rate'       => $total ? round(($total - $normal) / $total * 100, 1) : 0,
                    'avg'        => $avg !== null ? round($avg, 2) : null,
                    'min'        => $row?->min !== null ? round((float) $row->min, 2) : null,
                    'max'        => $row?->max !== null ? round((float) $row->max, 2) : null,
                    'std'        => $row?->std !== null ? round((float) $row->std, 2) : null,
                    // CV (std / avg): makin kecil makin stabil
                    'cv'         => $avg && $row?->std !== null ? round($row->std / $avg * 100, 1) : null,
                    // Avg vs standar CT (> 100% = lebih lambat)
                    'vs_target'  => $avg && $pattern->cycle_time > 0 ? round($avg / $pattern->cycle_time * 100, 1) : null,
                ];
            })
            ->values();

        // 5. Total pembacaan normal / abnormal
        $readings = $positions->sum('total');
        $normal   = $positions->sum('normal');
        $abnormal = $readings - $normal;

        // 6. Bottleneck = POS dengan avg tertinggi
        $bottleneck = $positions->filter(fn ($p) => $p['avg'] !== null)->sortByDesc('avg')->first();

        // 7. Qty produksi (product_ins, pcs) di time window yang sama
        $productIn = ProductIn::query()
            ->where('line_id', $lineId)
            ->whereBetween('time_in', $window)
            ->selectRaw('COALESCE(SUM(quantity), 0) AS qty, COUNT(*) AS entries')
            ->first();

        $qty = (int) $productIn->qty;

        // 8. Pcs terbaca CT = median pcs antar-POS (tahan 1 sensor bermasalah)
        $pcsPerPos = $positions->pluck('pcs')->filter()->values();
        $ctPcs     = $pcsPerPos->isNotEmpty() ? (int) round($pcsPerPos->median()) : 0;

        // 9. Coverage per POS = pcs terbaca / qty (100% = sama)
        $positions = $positions->map(fn ($p) => $p + [
            'coverage' => $qty > 0 ? round($p['pcs'] / $qty * 100, 1) : null,
        ]);

        // 10. Hasil
        return [
            'hasData'      => $readings > 0 || $qty > 0,
            'posCount'     => $posCount,
            'qty'          => $qty,
            'qtyEntries'   => (int) $productIn->entries,
            'ctPcs'        => $ctPcs,
            'gap'          => $ctPcs - $qty,
            'matchRate'    => $qty > 0 ? round($ctPcs / $qty * 100, 1) : null,
            'readings'     => $readings,
            'normal'       => $normal,
            'abnormal'     => $abnormal,
            'aboveUcl'     => $positions->sum('above_ucl'),
            'belowLcl'     => $positions->sum('below_lcl'),
            'normalRate'   => $readings ? round($normal / $readings * 100, 1) : 0,
            'abnormalRate' => $readings ? round($abnormal / $readings * 100, 1) : 0,
            'positions'    => $positions->all(),
            'bottleneck'   => $bottleneck,
            'window'       => [$window[0]->format('d M Y H:i'), $window[1]->format('d M Y H:i')],
        ];
    }

    /**
     * Hasil kosong (tidak ada pattern / time window).
     */
    private function empty(): array
    {
        return [
            'hasData' => false, 'posCount' => 0, 'qty' => 0, 'qtyEntries' => 0, 'ctPcs' => 0, 'gap' => 0,
            'matchRate' => null, 'readings' => 0, 'normal' => 0, 'abnormal' => 0, 'aboveUcl' => 0,
            'belowLcl' => 0, 'normalRate' => 0, 'abnormalRate' => 0, 'positions' => [], 'bottleneck' => null,
            'window' => null,
        ];
    }
}
