<?php

namespace App\Services\CycleTime;

use App\Models\Pattern;
use App\Models\SensorHistory;
use Carbon\Carbon;

/**
 * Saran batas kontrol (LCL/UCL) dari data historis memakai chart I-MR
 * (Individuals & Moving Range), sesuai AIAG SPC Manual / Montgomery:
 *
 *   UCL = x̄ + 2.66 · MR̄      LCL = x̄ − 2.66 · MR̄      (2.66 = 3 / d₂, d₂ = 1.128)
 *
 * Phase I: batas dihitung, titik di luar batas dibuang satu kali, lalu batas dihitung ulang.
 * Hasilnya hanya saran; tidak ada yang disimpan otomatis.
 */
class LimitSuggestionService
{
    private const E2 = 2.66;   // 3 / d₂ untuk n = 2
    private const D2 = 1.128;

    public const MIN_POINTS = 100; // baseline minimal per POS (AIAG: ±100 individu / 20–25 subgrup)

    public function suggest(Pattern $pattern, int $days = 14): array
    {
        $to   = now();
        $from = now()->subDays($days)->startOfDay();

        $positions = $pattern->sensors
            ->sortBy(fn ($sensor) => (int) $sensor->pivot->pos)
            ->map(function ($sensor) use ($pattern, $from, $to) {
                // Urut waktu: moving range harus dari siklus yang berurutan.
                $durations = SensorHistory::query()->where('line_id', $pattern->line_id)
                    ->where('pattern_id', $pattern->id)
                    ->where('sensor_id', $sensor->id)
                    ->whereBetween('time', [$from, $to])
                    ->whereNotNull('duration')
                    ->withinExceptTime()
                    ->orderBy('time')
                    ->orderBy('id')
                    ->pluck('duration')
                    ->map(fn ($d) => (float) $d)
                    ->all();

                return [
                    'sensor_id'   => $sensor->id,
                    'sensor_name' => $sensor->name,
                    'label'       => 'POS ' . $sensor->pivot->pos,
                ] + $this->analyse($durations);
            })
            ->values();

        $usable = $positions->where('sufficient', true);

        // Satu pasang batas per pattern: pakai envelope terluas agar variasi normal
        // setiap POS tetap di dalam batas.
        $suggested = $usable->isNotEmpty() ? [
            'lcl'        => round(max(0, $usable->min('lcl')), 1),
            'ucl'        => round($usable->max('ucl'), 1),
            'lcl_from'   => $usable->sortBy('lcl')->first()['label'],
            'ucl_from'   => $usable->sortByDesc('ucl')->first()['label'],
        ] : null;

        return [
            'pattern' => [
                'id'          => $pattern->id,
                'name'        => $pattern->name,
                'cycle_time'  => (float) $pattern->cycle_time,
                'min_time'    => (float) $pattern->min_time,
                'max_time'    => (float) $pattern->max_time,
                'except_time' => (float) $pattern->except_time,
            ],
            'period'     => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days],
            'min_points' => self::MIN_POINTS,
            'positions'  => $positions->all(),
            'suggested'  => $suggested,
            'warnings'   => $this->warnings($pattern, $suggested, $positions->all()),
        ];
    }

    /**
     * Statistik I-MR untuk satu deret durasi.
     */
    private function analyse(array $values): array
    {
        $n = count($values);

        if ($n < 2) {
            return ['n' => $n, 'sufficient' => false, 'excluded' => 0];
        }

        // Putaran 1: batas awal dari semua data.
        $first = $this->imr($values);

        // Phase I: buang titik di luar batas awal (penyebab khusus), hitung ulang dari sisanya.
        $kept     = array_values(array_filter($values, fn ($v) => $v >= $first['lcl'] && $v <= $first['ucl']));
        $excluded = $n - count($kept);
        $final    = count($kept) >= 2 ? $this->imr($kept) : $first;

        sort($kept);

        return [
            'n'          => $n,
            'used'       => count($kept),
            'excluded'   => $excluded,
            'sufficient' => count($kept) >= self::MIN_POINTS,
            'mean'       => round($final['mean'], 2),
            'mr_bar'     => round($final['mr_bar'], 2),
            'sigma'      => round($final['mr_bar'] / self::D2, 2),
            'ucl'        => round($final['ucl'], 2),
            'lcl'        => round($final['lcl'], 2),
            'skewness'   => round($this->skewness($kept), 2),
            // Batas berbasis persentil (setara ±3σ) — alternatif untuk distribusi miring.
            // Baru bermakna dengan data banyak (P99.865 butuh ±750 titik agar bukan sekadar nilai max).
            'p_low'      => round($this->percentile($kept, 0.135), 2),
            'p_high'     => round($this->percentile($kept, 99.865), 2),
            'min'        => round($kept[0] ?? 0, 2),
            'max'        => round(end($kept) ?: 0, 2),
        ];
    }

    private function imr(array $values): array
    {
        $mean = array_sum($values) / count($values);

        $ranges = [];
        for ($i = 1; $i < count($values); $i++) {
            $ranges[] = abs($values[$i] - $values[$i - 1]);
        }
        $mrBar = array_sum($ranges) / count($ranges);

        return [
            'mean'   => $mean,
            'mr_bar' => $mrBar,
            'ucl'    => $mean + self::E2 * $mrBar,
            'lcl'    => $mean - self::E2 * $mrBar,
        ];
    }

    private function skewness(array $values): float
    {
        $n = count($values);
        if ($n < 3) return 0.0;

        $mean = array_sum($values) / $n;
        $m2 = $m3 = 0.0;
        foreach ($values as $v) {
            $d   = $v - $mean;
            $m2 += $d ** 2;
            $m3 += $d ** 3;
        }
        $m2 /= $n;
        $m3 /= $n;

        return $m2 > 0 ? $m3 / ($m2 ** 1.5) : 0.0;
    }

    /** Persentil dengan interpolasi linear; $sorted harus sudah urut naik. */
    private function percentile(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 0) return 0.0;

        $rank  = ($p / 100) * ($n - 1);
        $lower = (int) floor($rank);
        $upper = (int) ceil($rank);

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($rank - $lower);
    }

    private function warnings(Pattern $pattern, ?array $suggested, array $positions): array
    {
        $w = [];

        foreach ($positions as $p) {
            if (!$p['sufficient']) {
                $w[] = "{$p['label']}: hanya " . ($p['used'] ?? $p['n']) . ' siklus valid (minimal ' . self::MIN_POINTS . '), tidak dipakai untuk saran.';
            } elseif (abs($p['skewness']) > 1) {
                $w[] = "{$p['label']}: distribusi miring (skewness {$p['skewness']}). Batas ±3σ kurang akurat; pertimbangkan batas persentil ({$p['p_low']}s – {$p['p_high']}s).";
            }
        }

        if (!$suggested) return $w;

        $target = (float) $pattern->cycle_time;

        if ($suggested['ucl'] <= $target) {
            $w[] = "UCL saran ({$suggested['ucl']}s) tidak lebih besar dari target ({$target}s). Proses berjalan lebih cepat dari target — tinjau ulang target cycle sebelum menyimpan, karena form mensyaratkan Max > Target.";
        }
        if ($suggested['lcl'] >= $target) {
            $w[] = "LCL saran ({$suggested['lcl']}s) tidak lebih kecil dari target ({$target}s). Proses lebih lambat dari target — tinjau target cycle, karena form mensyaratkan Min < Target.";
        }
        if ((float) $pattern->except_time > 0 && (float) $pattern->except_time < $suggested['ucl']) {
            $w[] = "Except time ({$pattern->except_time}s) lebih kecil dari UCL saran ({$suggested['ucl']}s). Form mensyaratkan Except ≥ Max, jadi Except time perlu dinaikkan.";
        }

        return $w;
    }
}
