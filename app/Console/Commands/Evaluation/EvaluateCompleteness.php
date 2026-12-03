<?php

namespace App\Console\Commands\Evaluation;

use App\Models\Sensor;
use App\Models\SensorHistory;
use Carbon\Carbon;

/**
 * Uji kelengkapan data & status (Tabel 3.3 baris 2).
 *
 * Setiap deteksi dalam rentang dicek ulang dengan aturan scheduler:
 *  - wajar kosong : deteksi pertama di rentang, sensor tidak dipakai pattern, atau jeda > 3 × UCL × cycle
 *  - harus lengkap: selain itu → durasi = selisih waktu / cycle (Persamaan 3.1), status dari LCL/UCL (Persamaan 3.2)
 */
class EvaluateCompleteness extends EvaluationCommand
{
    protected $signature = 'evaluate:completeness
        {--line= : ID line (default: line dengan data terakhir)}
        {--date= : Tanggal produksi (Y-m-d), dipakai bersama --shift}
        {--shift= : ID shift}
        {--from= : Awal rentang (Y-m-d H:i:s), menggantikan --date/--shift}
        {--to= : Akhir rentang (default: sekarang)}
        {--csv= : Simpan detail baris bermasalah ke CSV}';

    protected $description = 'Uji kelengkapan durasi & kesesuaian status sensor_histories dalam satu shift / rentang';

    private const TOLERANCE = 0.01; // detik

    public function handle(): int
    {
        $lineId = $this->resolveLineId();
        $range  = $lineId ? $this->resolveRange($lineId) : null;

        if (!$range) {
            $this->error('Tidak ada data / rentang shift tidak ditemukan. Isi --line, --date dan --shift, atau --from/--to.');
            return self::FAILURE;
        }

        [$from, $to, $label] = $range;
        $this->heading('UJI KELENGKAPAN DATA DAN STATUS', "Line $lineId · $label");

        $summary = [];
        $issues  = [];

        foreach (Sensor::query()->where('line_id', $lineId)->orderBy('id')->get() as $sensor) {
            $rows = SensorHistory::query()
                ->where('line_id', $lineId)
                ->where('sensor_id', $sensor->id)
                ->whereBetween('time', [$from, $to])
                ->orderBy('time')->orderBy('id')
                ->get(['id', 'time', 'pattern_id', 'duration', 'status']);

            if ($rows->isEmpty()) {
                continue;
            }

            $c = ['total' => $rows->count(), 'expected_empty' => 0, 'complete' => 0, 'missing' => 0, 'wrong_duration' => 0, 'wrong_status' => 0];

            foreach ($rows as $i => $row) {
                $time    = Carbon::parse($row->time);
                $pattern = $this->pattern($row->pattern_id) ?? $this->patternAt($lineId, $time);
                $pivot   = $pattern?->sensors->firstWhere('id', $sensor->id)?->pivot;

                // 1. Kapan baris ini memang tidak dihitung scheduler
                $reason = null;
                $diff   = 0;
                $cycle  = 1;
                if ($i === 0) {
                    $reason = 'deteksi pertama';
                } elseif (!$pattern || !$pivot) {
                    $reason = 'sensor tidak dipakai pattern';
                } else {
                    $cycle = max((int) $pivot->cycle, 1);
                    $diff  = Carbon::parse($rows[$i - 1]->time)->diffInSeconds($time);
                    if ($diff > (float) $pattern->max_time * $cycle * 3) {
                        $reason = 'line berhenti';
                    }
                }

                if ($reason !== null && $row->duration === null) {
                    $c['expected_empty']++;
                    continue;
                }

                if ($reason !== null) {
                    // Terisi padahal wajar kosong (mis. data impor): tetap dihitung lengkap, durasi tidak dicek
                    $c['complete']++;
                    continue;
                }

                // 2. Harus lengkap
                if ($row->duration === null) {
                    $c['missing']++;
                    $issues[] = [$row->id, $sensor->name, $time->format('Y-m-d H:i:s'), 'kosong', '', '', '', ''];
                    continue;
                }

                $c['complete']++;

                $expectedDuration = $diff / $cycle;
                $expectedStatus   = ($expectedDuration < (float) $pattern->min_time || $expectedDuration > (float) $pattern->max_time) ? 0 : 1;
                $storedStatus     = (int) $row->status;
                $durationOk       = abs((float) $row->duration - $expectedDuration) <= self::TOLERANCE;
                // Status dicek terhadap durasi yang TERSIMPAN (aturan LCL/UCL), terpisah dari benar-tidaknya durasi
                $statusFromStored = ((float) $row->duration < (float) $pattern->min_time || (float) $row->duration > (float) $pattern->max_time) ? 0 : 1;

                if (!$durationOk) {
                    $c['wrong_duration']++;
                }
                if ($storedStatus !== $statusFromStored) {
                    $c['wrong_status']++;
                }
                if (!$durationOk || $storedStatus !== $statusFromStored) {
                    $issues[] = [
                        $row->id, $sensor->name, $time->format('Y-m-d H:i:s'),
                        $durationOk ? 'status' : ($storedStatus !== $statusFromStored ? 'durasi+status' : 'durasi'),
                        $row->duration, round($expectedDuration, 2), $storedStatus, $expectedStatus,
                    ];
                }
            }

            $summary[$sensor->name] = $c;
        }

        if (!$summary) {
            $this->warn('Tidak ada deteksi pada rentang ini.');
            return self::SUCCESS;
        }

        // 3. Ringkasan per sensor + total
        $total = array_fill_keys(array_keys(reset($summary)), 0);
        $table = [];
        foreach ($summary as $name => $c) {
            foreach ($c as $k => $v) {
                $total[$k] += $v;
            }
            $table[] = $this->row($name, $c);
        }
        $table[] = $this->row('TOTAL', $total);

        $this->table(
            ['Sensor', 'Deteksi', 'Wajar kosong', 'Harus lengkap', 'Lengkap', 'Kosong', 'Durasi salah', 'Status salah', '% lengkap', '% status sesuai'],
            $table
        );

        $mustBeComplete = $total['total'] - $total['expected_empty'];
        $this->line('Wajar kosong = deteksi pertama di rentang, sensor tidak dipakai pattern, atau jeda > 3 × UCL × cycle (line berhenti).');
        $this->line('Durasi dicek terhadap selisih waktu / cycle (toleransi ' . self::TOLERANCE . ' s); status dicek terhadap LCL/UCL pattern baris itu.');
        $this->newLine();
        $this->info('Untuk Tabel 4.4: ' . $this->pct($total['complete'], $mustBeComplete) . ' baris lengkap ('
            . $total['complete'] . ' dari ' . $mustBeComplete . '), durasi sesuai '
            . $this->pct($total['complete'] - $total['wrong_duration'], $total['complete']) . ', status sesuai '
            . $this->pct($total['complete'] - $total['wrong_status'], $total['complete']) . '.');

        if ($total['wrong_duration'] > $total['complete'] / 2) {
            $this->warn('Lebih dari separuh durasi tidak cocok dengan selisih waktu. Pada data hasil seeder/impor ini wajar; pada data line berarti ada yang perlu diperiksa.');
        }

        $this->writeCsv(['id', 'sensor', 'waktu', 'masalah', 'durasi_tersimpan', 'durasi_seharusnya', 'status_tersimpan', 'status_seharusnya'], $issues);

        return self::SUCCESS;
    }

    private function row(string $name, array $c): array
    {
        $must = $c['total'] - $c['expected_empty'];

        return [
            $name, $c['total'], $c['expected_empty'], $must, $c['complete'], $c['missing'],
            $c['wrong_duration'], $c['wrong_status'],
            $this->pct($c['complete'], $must),
            $this->pct($c['complete'] - $c['wrong_status'], $c['complete']),
        ];
    }
}
