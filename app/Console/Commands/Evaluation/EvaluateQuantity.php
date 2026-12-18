<?php

namespace App\Console\Commands\Evaluation;

use App\Models\SensorHistory;
use App\Models\Shift;
use App\Services\CycleTime\AnalysisService;
use App\Services\CycleTime\FilterService;
use Carbon\CarbonPeriod;

/**
 * Uji kesesuaian jumlah produk (Tabel 3.3 baris 5): produk terbaca sensor (median antar-POS)
 * dibanding quantity product in, per shift. Angka sama dengan halaman analisis (AnalysisService).
 */
class EvaluateQuantity extends EvaluationCommand
{
    protected $signature = 'evaluate:quantity
        {--line= : ID line (default: line dengan data terakhir)}
        {--from-date= : Tanggal produksi awal (Y-m-d), default tanggal data terakhir}
        {--to-date= : Tanggal produksi akhir (Y-m-d), default sama dengan --from-date}
        {--threshold=95 : Ambang kecocokan (%) untuk status Lulus}
        {--csv= : Simpan hasil per shift ke CSV}';

    protected $description = 'Uji kesesuaian jumlah produk terbaca sensor terhadap quantity product in, per shift';

    public function handle(AnalysisService $analysis, FilterService $filter): int
    {
        $lineId = $this->resolveLineId();
        if (!$lineId) {
            $this->error('Tidak ada data sensor.');
            return self::FAILURE;
        }

        $fromDate = $this->option('from-date') ?: $this->resolveShift($lineId)[0];
        $toDate   = $this->option('to-date') ?: $fromDate;

        if (!$fromDate) {
            $this->error('Tanggal tidak dapat ditentukan. Isi --from-date.');
            return self::FAILURE;
        }

        $this->heading('UJI KESESUAIAN JUMLAH PRODUK', "Line $lineId · $fromDate s.d. $toDate");

        $threshold = (float) $this->option('threshold');
        $shifts    = Shift::query()->where('line_id', $lineId)->orderBy('time_start')->get();
        $rows      = [];
        $rates     = [];

        foreach (CarbonPeriod::create($fromDate, $toDate) as $day) {
            $date = $day->toDateString();

            foreach ($shifts as $shift) {
                $window = $filter->workWindow($date, $shift->id);
                if (!$window) {
                    continue;
                }

                // Pattern dominan pada shift ini (pattern bisa berganti di tengah shift)
                $patternId = SensorHistory::query()
                    ->where('line_id', $lineId)
                    ->whereBetween('time', $window)
                    ->whereNotNull('pattern_id')
                    ->selectRaw('pattern_id, COUNT(*) AS n')
                    ->groupBy('pattern_id')
                    ->orderByDesc('n')
                    ->value('pattern_id');

                $result = $analysis->get($lineId, $this->pattern($patternId), $date, $shift->id);

                if (!$result['hasData']) {
                    continue;
                }

                $rate = $result['matchRate'];
                if ($rate !== null) {
                    $rates[] = $rate;
                }

                $rows[] = [
                    $date, $shift->name, $this->pattern($patternId)?->name ?? '-',
                    $result['qty'], $result['ctPcs'], sprintf('%+d', $result['gap']),
                    $rate === null ? '-' : $this->num($rate, 1) . '%',
                    $rate === null ? 'qty kosong' : (abs(100 - $rate) <= 100 - $threshold ? 'Lulus' : 'Tidak'),
                ];
            }
        }

        if (!$rows) {
            $this->warn('Tidak ada data produksi maupun cycle time pada tanggal ini.');
            return self::SUCCESS;
        }

        $this->table(['Tanggal', 'Shift', 'Pattern', 'Qty in (pcs)', 'Terbaca sensor (pcs)', 'Selisih', 'Kecocokan', "±" . (100 - $threshold) . '%'], $rows);
        $this->line('Terbaca sensor = median jumlah produk antar-POS dalam jam kerja shift (sama dengan halaman analisis).');

        if ($rates) {
            $mean = array_sum($rates) / count($rates);
            $this->info('Untuk Tabel 4.4: kecocokan rata-rata ' . $this->num($mean, 1) . '% pada ' . count($rates) . ' shift (rentang '
                . $this->num(min($rates), 1) . '% – ' . $this->num(max($rates), 1) . '%).');
        } else {
            $this->warn('Quantity product in kosong pada semua shift: pastikan sinkronisasi pokayoke (app:sync-product-in) berjalan.');
        }

        $this->writeCsv(['tanggal', 'shift', 'pattern', 'qty_in', 'terbaca_sensor', 'selisih', 'kecocokan', 'status'], $rows);

        return self::SUCCESS;
    }
}
