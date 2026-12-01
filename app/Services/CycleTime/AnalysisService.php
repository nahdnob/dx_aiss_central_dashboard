<?php

namespace App\Services\CycleTime;

use App\Models\Pattern;
use App\Models\ProductIn;
use App\Models\SensorHistory;

/**
 * Ringkasan analisis cycle time untuk satu shift: qty produksi vs siklus CT,
 * normal/abnormal, dan statistik per POS.
 */
class AnalysisService
{
    public function __construct(private FilterService $filterService) {}

    public function get(?int $lineId, ?Pattern $pattern, $date, $shiftId): array
    {
        // Jam kerja shift (work_hours); dipakai untuk Qty In dan pembacaan CT agar perbandingan setara
        $window = $this->filterService->workWindow($date, $shiftId);

        if (!$window || !$pattern) {
            return $this->empty();
        }

        $posLabels = $pattern->posLabels();               // [sensor_id => 'POS n']
        $posCount  = max(count($posLabels), 1);
        $maxTime   = (float) $pattern->max_time;
        $minTime   = (float) $pattern->min_time;

        // ── Pembacaan sensor (filter sama dengan scatter: di atas except_time) ──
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

        // Statistik per POS (urut POS, termasuk POS tanpa data)
        $positions = $pattern->sensors
            ->sortBy(fn ($s) => (int) $s->pivot->pos)
            ->map(function ($sensor) use ($perSensor, $posLabels, $pattern) {
                $row    = $perSensor->get($sensor->id);
                $total  = (int) ($row->total ?? 0);
                $normal = (int) ($row->normal ?? 0);
                $avg    = $row?->avg !== null ? (float) $row->avg : null;
                $cycle  = max((int) $sensor->pivot->cycle, 1); // jumlah barang per pembacaan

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
                    // Koefisien variasi: makin kecil makin stabil
                    'cv'         => $avg && $row?->std !== null ? round($row->std / $avg * 100, 1) : null,
                    // Rata-rata dibanding standar cycle time (> 100% = lebih lambat dari standar)
                    'vs_target'  => $avg && $pattern->cycle_time > 0 ? round($avg / $pattern->cycle_time * 100, 1) : null,
                ];
            })
            ->values();

        $readings = $positions->sum('total');
        $normal   = $positions->sum('normal');
        $abnormal = $readings - $normal;

        // POS paling lambat (rata-rata tertinggi) = kandidat bottleneck
        $bottleneck = $positions->filter(fn ($p) => $p['avg'] !== null)->sortByDesc('avg')->first();

        // ── Qty produksi (Product In, satuan pcs) pada shift yang sama ──
        $productIn = ProductIn::query()
            ->where('line_id', $lineId)
            ->whereBetween('time_in', $window)
            ->selectRaw('COALESCE(SUM(quantity), 0) AS qty, COUNT(*) AS entries')
            ->first();

        $qty = (int) $productIn->qty;

        // Pcs terbaca CT = median pcs antar-POS (pembacaan × cycle), tahan terhadap 1 sensor yang bermasalah
        $pcsPerPos = $positions->pluck('pcs')->filter()->values();
        $ctPcs     = $pcsPerPos->isNotEmpty() ? (int) round($pcsPerPos->median()) : 0;

        // Cakupan tiap POS terhadap qty (100% = jumlah pcs terbaca sama dengan qty)
        $positions = $positions->map(fn ($p) => $p + [
            'coverage' => $qty > 0 ? round($p['pcs'] / $qty * 100, 1) : null,
        ]);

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
