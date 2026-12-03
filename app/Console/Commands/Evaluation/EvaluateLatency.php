<?php

namespace App\Console\Commands\Evaluation;

use App\Models\SensorHistory;
use Carbon\Carbon;

/**
 * Uji jeda data (Tabel 3.3 baris 6) dari data asli:
 *  - jeda insert   = created_at − time   (Node-RED membaca PLC lalu insert; valid bila Node-RED mengisi created_at = NOW())
 *  - jeda lengkap  = updated_at − time   (scheduler mengisi durasi & status → updated_at)
 *  - jeda tampil   ≤ jeda lengkap + 60 s (halaman monitoring dimuat ulang tiap 60 detik)
 */
class EvaluateLatency extends EvaluationCommand
{
    protected $signature = 'evaluate:latency
        {--line= : ID line (default: line dengan data terakhir)}
        {--date= : Tanggal produksi (Y-m-d), dipakai bersama --shift}
        {--shift= : ID shift}
        {--from= : Awal rentang (Y-m-d H:i:s), menggantikan --date/--shift}
        {--to= : Akhir rentang (default: sekarang)}
        {--reload=60 : Interval muat ulang halaman monitoring (detik)}
        {--limit=900 : Batas jeda wajar (detik); di atasnya dianggap data susulan/impor dan dipisahkan}
        {--csv= : Simpan jeda per baris ke CSV}';

    protected $description = 'Uji jeda dari waktu deteksi sampai data tersimpan dan lengkap';

    public function handle(): int
    {
        $lineId = $this->resolveLineId();
        $range  = $lineId ? $this->resolveRange($lineId) : null;

        if (!$range) {
            $this->error('Tidak ada data / rentang shift tidak ditemukan. Isi --line, --date dan --shift, atau --from/--to.');
            return self::FAILURE;
        }

        [$from, $to, $label] = $range;
        $this->heading('UJI JEDA DATA', "Line $lineId · $label");

        $limit  = (int) $this->option('limit');
        $reload = (int) $this->option('reload');

        $rows = SensorHistory::query()
            ->where('line_id', $lineId)
            ->whereBetween('time', [$from, $to])
            ->whereNotNull('duration')
            ->get(['id', 'sensor_id', 'time', 'created_at', 'updated_at']);

        if ($rows->isEmpty()) {
            $this->warn('Tidak ada baris lengkap pada rentang ini.');
            return self::SUCCESS;
        }

        $insert = $complete = [];
        $invalid = $outliers = 0;
        $detail = [];

        foreach ($rows as $row) {
            $time = Carbon::parse($row->time);
            $ins  = $row->created_at ? $time->diffInSeconds($row->created_at, false) : null;
            $com  = $row->updated_at ? $time->diffInSeconds($row->updated_at, false) : null;

            // Jeda negatif = created_at/updated_at sebelum kejadian → data seeder/impor, bukan hasil alur asli
            if ($ins === null || $com === null || $ins < 0 || $com < 0) {
                $invalid++;
                continue;
            }
            if ($com > $limit) {
                $outliers++;
                continue;
            }

            $insert[]   = $ins;
            $complete[] = $com;
            $detail[]   = [$row->id, $row->sensor_id, $time->format('Y-m-d H:i:s'), $ins, $com];
        }

        $si = self::stats($insert);
        $sc = self::stats($complete);

        if ($sc['n'] > 0) {
            $this->table(['Jeda', 'n', 'Rata-rata (s)', 'Median (s)', 'P95 (s)', 'Maks (s)'], [
                ['Deteksi → tersimpan (insert Node-RED)', $si['n'], $this->num($si['mean'], 1), $this->num($si['median'], 1), $this->num($si['p95'], 1), $this->num($si['max'], 1)],
                ['Deteksi → lengkap (scheduler)', $sc['n'], $this->num($sc['mean'], 1), $this->num($sc['median'], 1), $this->num($sc['p95'], 1), $this->num($sc['max'], 1)],
            ]);

            $this->info('Untuk Tabel 4.4: jeda sampai data lengkap rata-rata ' . $this->num($sc['mean'], 1) . ' s (P95 '
                . $this->num($sc['p95'], 1) . ' s, maks ' . $this->num($sc['max'], 1) . ' s).');
            $this->info("Ditambah muat ulang halaman tiap {$reload} s: jeda tampil maksimum ≈ " . $this->num($sc['max'] + $reload, 0) . ' s.');
        }

        if ($invalid > 0) {
            $this->warn("$invalid dari {$rows->count()} baris dilewati: created_at/updated_at kosong atau lebih awal dari waktu deteksi. "
                . 'Itu ciri data seeder/impor; jeda hanya bermakna untuk data yang masuk lewat Node-RED dan diolah scheduler.');
        }
        if ($outliers > 0) {
            $this->warn("$outliers baris dengan jeda > {$limit} s dipisahkan (data susulan, mis. scheduler sempat mati). Ubah dengan --limit.");
        }

        $this->writeCsv(['id', 'sensor_id', 'waktu_deteksi', 'jeda_insert_detik', 'jeda_lengkap_detik'], $detail);

        return self::SUCCESS;
    }
}
