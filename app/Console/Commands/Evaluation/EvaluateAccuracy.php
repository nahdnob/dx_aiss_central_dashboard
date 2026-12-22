<?php

namespace App\Console\Commands\Evaluation;

use App\Models\SensorHistory;
use Carbon\Carbon;

/**
 * Uji akurasi cycle time terhadap time study manual (Tabel 3.3 baris 4, Persamaan 3.3).
 *
 * Tanpa --manual : ekspor CT sistem per POS pada rentang pengamatan (untuk dicocokkan dengan lembar stopwatch).
 * Dengan --manual: CSV hasil stopwatch (kolom pos;ct) → selisih rata-rata per POS terhadap sistem.
 */
class EvaluateAccuracy extends EvaluationCommand
{
    protected $signature = 'evaluate:accuracy
        {--line= : ID line (default: line dengan data terakhir)}
        {--date= : Tanggal produksi (Y-m-d), dipakai bersama --shift}
        {--shift= : ID shift}
        {--from= : Awal pengamatan (Y-m-d H:i:s), menggantikan --date/--shift}
        {--to= : Akhir pengamatan (default: sekarang)}
        {--pos=* : Batasi ke POS tertentu (nomor), boleh diulang}
        {--manual= : CSV time study manual, kolom "pos" dan "ct" (detik)}
        {--threshold=5 : Ambang selisih rata-rata (%) untuk status Lulus}
        {--csv= : Simpan CT sistem per deteksi (tanpa --manual) atau perbandingan per POS (dengan --manual)}';

    protected $description = 'Uji akurasi cycle time sistem terhadap time study manual';

    public function handle(): int
    {
        $lineId = $this->resolveLineId();
        $range  = $lineId ? $this->resolveRange($lineId) : null;

        if (!$range) {
            $this->error('Tidak ada data / rentang shift tidak ditemukan. Isi --line, --date dan --shift, atau --from/--to.');
            return self::FAILURE;
        }

        [$from, $to, $label] = $range;
        $this->heading('UJI AKURASI CYCLE TIME', "Line $lineId · $label");

        // 1. CT sistem per POS (sama dengan yang tampil di grafik: durasi terisi, tidak melebihi except time)
        $onlyPos = array_map('intval', (array) $this->option('pos'));
        $system  = [];   // pos => [ct, ...]
        $detail  = [];

        $rows = SensorHistory::query()
            ->with('sensor:id,name')
            ->where('line_id', $lineId)
            ->whereBetween('time', [$from, $to])
            ->whereNotNull('duration')
            ->withinExceptTime()
            ->orderBy('time')->orderBy('id')
            ->get(['id', 'sensor_id', 'pattern_id', 'time', 'duration', 'status']);

        foreach ($rows as $row) {
            $pos = $this->pattern($row->pattern_id)?->sensors->firstWhere('id', $row->sensor_id)?->pivot->pos;
            if ($pos === null || ($onlyPos && !in_array((int) $pos, $onlyPos, true))) {
                continue;
            }

            $system[(int) $pos][] = (float) $row->duration;
            $detail[] = [
                'POS ' . $pos, $row->sensor?->name, count($system[(int) $pos]),
                Carbon::parse($row->time)->format('Y-m-d H:i:s'), (float) $row->duration,
                $row->status ? 'normal' : 'abnormal',
            ];
        }
        ksort($system);

        if (!$system) {
            $this->warn('Tidak ada cycle time pada rentang ini.');
            return self::SUCCESS;
        }

        $manualPath = $this->option('manual');

        // 2a. Mode ekspor: ringkasan sistem + CSV per deteksi untuk dicocokkan dengan stopwatch
        if (!$manualPath) {
            $this->table(['POS', 'Siklus', 'Rata-rata (s)', 'Median (s)', 'Min (s)', 'Maks (s)'], array_map(
                fn ($pos, $values) => ['POS ' . $pos, ...$this->statRow($values)],
                array_keys($system), $system
            ));
            $this->line('Ekspor detail dengan --csv=..., lalu bandingkan dengan --manual=time-study.csv (kolom: pos;ct).');
            $this->writeCsv(['pos', 'sensor', 'urutan', 'waktu', 'ct_sistem_detik', 'status'], $detail);

            return self::SUCCESS;
        }

        // 2b. Mode banding: rata-rata manual vs sistem per POS (Persamaan 3.3)
        $manual = $this->readManual($manualPath);
        if ($manual === null) {
            return self::FAILURE;
        }

        $threshold = (float) $this->option('threshold');
        $out       = [];
        $errors    = [];

        foreach ($manual as $pos => $values) {
            $sys = self::stats($system[$pos] ?? []);
            $man = self::stats($values);

            if (!$sys['n']) {
                $out[] = ['POS ' . $pos, $man['n'], $this->num($man['mean']), 0, '-', '-', 'tidak ada data sistem'];
                continue;
            }

            $error    = abs($sys['mean'] - $man['mean']) / $man['mean'] * 100;
            $errors[] = $error;
            $out[]    = ['POS ' . $pos, $man['n'], $this->num($man['mean']), $sys['n'], $this->num($sys['mean']),
                $this->num($error) . '%', $error <= $threshold ? 'Lulus' : 'Tidak'];
        }

        $this->table(['POS', 'Siklus manual', 'Rata-rata manual (s)', 'Siklus sistem', 'Rata-rata sistem (s)', 'Selisih', "≤ {$threshold}%"], $out);

        if ($errors) {
            $mean = array_sum($errors) / count($errors);
            $this->info('Untuk Tabel 4.4: rata-rata selisih ' . $this->num($mean) . '% terhadap time study manual pada '
                . count($errors) . ' POS (' . array_sum(array_map(fn ($v) => count($v), $manual)) . ' siklus manual), '
                . ($mean <= $threshold ? 'di bawah' : 'di atas') . " ambang {$threshold}%.");
        }

        $this->writeCsv(['pos', 'siklus_manual', 'rata_manual', 'siklus_sistem', 'rata_sistem', 'selisih_persen', 'status'], $out);

        return self::SUCCESS;
    }

    private function statRow(array $values): array
    {
        $s = self::stats($values);

        return [$s['n'], $this->num($s['mean']), $this->num($s['median']), $this->num($s['min']), $this->num($s['max'])];
    }

    /**
     * CSV time study: kolom "pos" (1 atau "POS 1") dan "ct" (detik, koma/titik desimal). Pemisah ; atau ,.
     *
     * @return array<int, array<float>>|null
     */
    private function readManual(string $path): ?array
    {
        if (!is_readable($path)) {
            $this->error("File tidak ditemukan: $path");
            return null;
        }

        $lines = preg_split('/\r\n|\n|\r/', trim(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path))));
        $sep   = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $head  = array_map(fn ($h) => strtolower(trim($h)), str_getcsv(array_shift($lines), $sep));
        $iPos  = array_search('pos', $head, true);
        $iCt   = array_search('ct', $head, true);

        if ($iPos === false || $iCt === false) {
            $this->error('Header CSV harus memuat kolom "pos" dan "ct".');
            return null;
        }

        $out = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = str_getcsv($line, $sep);
            $pos  = (int) preg_replace('/\D/', '', $cols[$iPos] ?? '');
            $ct   = (float) str_replace(',', '.', trim($cols[$iCt] ?? ''));

            if ($pos <= 0 || $ct <= 0) {
                $this->warn('Baris ' . ($n + 2) . " dilewati: \"$line\"");
                continue;
            }
            $out[$pos][] = $ct;
        }
        ksort($out);

        return $out;
    }
}
