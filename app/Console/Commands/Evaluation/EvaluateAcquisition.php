<?php

namespace App\Console\Commands\Evaluation;

use App\Models\Sensor;
use App\Models\SensorHistory;
use Illuminate\Support\Facades\DB;

/**
 * Uji keandalan akuisisi (Tabel 3.3 baris 3): jumlah deteksi di MySQL dibanding hitungan PLC, plus baris ganda.
 * Hitungan PLC dimasukkan manual: --plc="1=320,2=318" (sensor_id=jumlah).
 */
class EvaluateAcquisition extends EvaluationCommand
{
    protected $signature = 'evaluate:acquisition
        {--line= : ID line (default: line dengan data terakhir)}
        {--date= : Tanggal produksi (Y-m-d), dipakai bersama --shift}
        {--shift= : ID shift}
        {--from= : Awal rentang (Y-m-d H:i:s), menggantikan --date/--shift}
        {--to= : Akhir rentang (default: sekarang)}
        {--plc= : Hitungan deteksi dari PLC per sensor, mis. "1=320,2=318"}
        {--csv= : Simpan ringkasan ke CSV}';

    protected $description = 'Uji keandalan akuisisi: baris MySQL vs hitungan PLC, dan deteksi ganda';

    public function handle(): int
    {
        $lineId = $this->resolveLineId();
        $range  = $lineId ? $this->resolveRange($lineId) : null;

        if (!$range) {
            $this->error('Tidak ada data / rentang shift tidak ditemukan. Isi --line, --date dan --shift, atau --from/--to.');
            return self::FAILURE;
        }

        [$from, $to, $label] = $range;
        $this->heading('UJI KEANDALAN AKUISISI', "Line $lineId · $label");

        $plc = $this->parsePlc((string) $this->option('plc'));

        // 1. Jumlah baris & baris ganda (sensor + waktu sama) per sensor
        $counts = SensorHistory::query()
            ->where('line_id', $lineId)
            ->whereBetween('time', [$from, $to])
            ->selectRaw('sensor_id, COUNT(*) AS total, COUNT(DISTINCT time) AS distinct_time')
            ->groupBy('sensor_id')
            ->get()
            ->keyBy('sensor_id');

        $rows   = [];
        $totals = ['mysql' => 0, 'dup' => 0, 'plc' => 0, 'diff' => 0];

        foreach (Sensor::query()->where('line_id', $lineId)->orderBy('id')->get() as $sensor) {
            $row = $counts->get($sensor->id);
            if (!$row && !isset($plc[$sensor->id])) {
                continue;
            }

            $mysql = (int) ($row->total ?? 0);
            $dup   = $mysql - (int) ($row->distinct_time ?? 0);
            $p     = $plc[$sensor->id] ?? null;
            // Selisih dihitung dari baris unik: baris ganda bukan deteksi tambahan
            $diff  = $p === null ? null : ($mysql - $dup) - $p;

            $totals['mysql'] += $mysql;
            $totals['dup']   += $dup;
            if ($p !== null) {
                $totals['plc']  += $p;
                $totals['diff'] += abs($diff);
            }

            $rows[] = [$sensor->id, $sensor->name, $mysql, $dup, $p ?? '-', $diff === null ? '-' : sprintf('%+d', $diff)];
        }

        if (!$rows) {
            $this->warn('Tidak ada deteksi pada rentang ini.');
            return self::SUCCESS;
        }

        $this->table(['ID', 'Sensor', 'Baris MySQL', 'Baris ganda', 'Hitungan PLC', 'Selisih (unik − PLC)'], $rows);

        // 2. Ringkasan
        $this->info("Untuk Tabel 4.4: {$totals['mysql']} baris MySQL, {$totals['dup']} baris ganda"
            . ($plc ? ", total hitungan PLC {$totals['plc']}, total selisih mutlak {$totals['diff']} ("
                . $this->pct($totals['diff'], $totals['plc']) . ')' : '') . '.');

        if (!$plc) {
            $this->line('Tambahkan --plc="sensor_id=jumlah,..." dari counter PLC pada rentang yang sama untuk membandingkan.');
        }

        // 3. Contoh baris ganda untuk ditelusuri
        if ($totals['dup'] > 0) {
            $examples = SensorHistory::query()
                ->where('line_id', $lineId)
                ->whereBetween('time', [$from, $to])
                ->select('sensor_id', 'time', DB::raw('COUNT(*) AS n'))
                ->groupBy('sensor_id', 'time')
                ->having('n', '>', 1)
                ->limit(10)
                ->get();
            $this->warn('Contoh deteksi ganda (sensor, waktu, jumlah):');
            foreach ($examples as $e) {
                $this->line("  sensor {$e->sensor_id} · {$e->time} · {$e->n}x");
            }
        }

        $this->writeCsv(['sensor_id', 'sensor', 'baris_mysql', 'baris_ganda', 'hitungan_plc', 'selisih'], $rows);

        return self::SUCCESS;
    }

    /** "1=320, 2=318" → [1 => 320, 2 => 318] */
    private function parsePlc(string $value): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $value))) as $pair) {
            if (preg_match('/^(\d+)\s*=\s*(\d+)$/', $pair, $m)) {
                $out[(int) $m[1]] = (int) $m[2];
            } else {
                $this->warn("Format --plc tidak dikenali: \"$pair\" (pakai sensor_id=jumlah)");
            }
        }

        return $out;
    }
}
