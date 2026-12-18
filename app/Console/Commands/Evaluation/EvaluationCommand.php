<?php

namespace App\Console\Commands\Evaluation;

use App\Models\Pattern;
use App\Models\PatternHistory;
use App\Models\SensorHistory;
use App\Models\Shift;
use App\Services\CycleTime\FilterService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Dasar perintah evaluate:* (alat uji untuk Tabel 4.4 laporan).
 *  - line   : --line, default line dengan data sensor terakhir
 *  - shift  : --date + --shift → rentang jam kerja shift (work_hours), default shift data terakhir
 *  - rentang: --from + --to (datetime) menggantikan shift bila diisi
 *  - CSV    : --csv=path untuk menyimpan hasil lengkap
 */
abstract class EvaluationCommand extends Command
{
    /* =====================================================================
     |  KONTEKS: line, shift, rentang waktu
     * ===================================================================== */

    protected function resolveLineId(): ?int
    {
        if ($this->option('line')) {
            return (int) $this->option('line');
        }

        return SensorHistory::query()->latest('time')->value('line_id');
    }

    /**
     * Rentang waktu uji: --from/--to, atau jam kerja shift (--date/--shift, default shift data terakhir).
     *
     * @return array{0: Carbon, 1: Carbon, 2: string} [awal, akhir, label]
     */
    protected function resolveRange(int $lineId): ?array
    {
        if ($this->hasOption('from') && $this->option('from')) {
            $from = Carbon::parse($this->option('from'));
            $to   = $this->option('to') ? Carbon::parse($this->option('to')) : now();

            return [$from, $to, $from->format('Y-m-d H:i') . ' – ' . $to->format('Y-m-d H:i')];
        }

        [$date, $shiftId] = $this->resolveShift($lineId);

        if (!$date || !$shiftId) {
            return null;
        }

        $window = app(FilterService::class)->workWindow($date, $shiftId);
        $name   = Shift::query()->whereKey($shiftId)->value('name');

        return $window ? [$window[0], $window[1], "$date, $name (" . $window[0]->format('d M H:i') . ' – ' . $window[1]->format('d M H:i') . ')'] : null;
    }

    /**
     * Tanggal produksi & shift: dari opsi, atau dari deteksi terakhir line ini.
     *
     * @return array{0: ?string, 1: ?int}
     */
    protected function resolveShift(int $lineId): array
    {
        if ($this->hasOption('date') && $this->option('date') && $this->option('shift')) {
            return [$this->option('date'), (int) $this->option('shift')];
        }

        $latest = SensorHistory::query()->where('line_id', $lineId)->latest('time')->value('time');

        if (!$latest) {
            return [null, null];
        }

        return $this->shiftAt($lineId, Carbon::parse($latest));
    }

    /**
     * Shift line ini yang jam kerjanya mencakup $time (shift malam: tanggal produksi = hari mulai shift).
     *
     * @return array{0: ?string, 1: ?int}
     */
    protected function shiftAt(int $lineId, Carbon $time): array
    {
        $filter = app(FilterService::class);

        foreach (Shift::query()->where('line_id', $lineId)->get() as $shift) {
            foreach ([$time->toDateString(), $time->copy()->subDay()->toDateString()] as $date) {
                $window = $filter->workWindow($date, $shift->id);

                if ($window && $time->betweenIncluded($window[0], $window[1])) {
                    return [$date, $shift->id];
                }
            }
        }

        return [null, null];
    }

    /**
     * Pattern yang berjalan pada $time (catatan pattern_histories terakhir sebelum $time).
     */
    protected function patternAt(int $lineId, Carbon $time): ?Pattern
    {
        $patternId = PatternHistory::query()->where('line_id', $lineId)
            ->where('created_at', '<=', $time)
            ->latest('created_at')
            ->value('pattern_id')
            ?? PatternHistory::query()->where('line_id', $lineId)->latest('created_at')->value('pattern_id');

        return $patternId ? $this->pattern($patternId) : null;
    }

    /** Pattern + sensor (pos, cycle), di-cache per perintah. */
    protected function pattern(?int $id): ?Pattern
    {
        static $cache = [];

        if (!$id) {
            return null;
        }

        return $cache[$id] ??= Pattern::query()->with('sensors')->find($id);
    }

    /* =====================================================================
     |  STATISTIK & FORMAT
     * ===================================================================== */

    /**
     * @param  array<float>  $values
     * @return array{n: int, mean: ?float, median: ?float, p95: ?float, min: ?float, max: ?float}
     */
    public static function stats(array $values): array
    {
        $values = array_values($values);
        sort($values);
        $n = count($values);

        if ($n === 0) {
            return ['n' => 0, 'mean' => null, 'median' => null, 'p95' => null, 'min' => null, 'max' => null];
        }

        return [
            'n'      => $n,
            'mean'   => array_sum($values) / $n,
            'median' => self::percentile($values, 50),
            'p95'    => self::percentile($values, 95),
            'min'    => $values[0],
            'max'    => $values[$n - 1],
        ];
    }

    /** Persentil dengan interpolasi linear; $sorted harus urut naik. */
    public static function percentile(array $sorted, float $p): float
    {
        $rank  = ($p / 100) * (count($sorted) - 1);
        $lower = (int) floor($rank);
        $upper = (int) ceil($rank);

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($rank - $lower);
    }

    protected function num(?float $value, int $decimals = 2): string
    {
        return $value === null ? '-' : number_format($value, $decimals, ',', '.');
    }

    protected function pct(int|float $part, int|float $whole): string
    {
        return $whole > 0 ? number_format($part / $whole * 100, 1, ',', '.') . '%' : '-';
    }

    /**
     * Simpan CSV bila --csv diisi (pemisah ';' agar langsung terbuka benar di Excel berlocale Indonesia).
     */
    protected function writeCsv(array $headers, iterable $rows): void
    {
        $path = $this->option('csv');

        if (!$path) {
            return;
        }

        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF"); // BOM: Excel membaca UTF-8 dengan benar
        fputcsv($handle, $headers, ';');

        foreach ($rows as $row) {
            // Desimal koma, sesuai pemisah ';' pada Excel berlocale Indonesia
            fputcsv($handle, array_map(fn ($v) => is_float($v) ? str_replace('.', ',', (string) $v) : $v, $row), ';');
        }

        fclose($handle);
        $this->info("CSV disimpan: $path");
    }

    protected function heading(string $title, string $scope): void
    {
        $this->newLine();
        $this->line("<options=bold>$title</>");
        $this->line($scope);
        $this->newLine();
    }
}
