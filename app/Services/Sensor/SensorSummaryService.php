<?php

namespace App\Services\Sensor;

use App\Models\Line;
use App\Models\SensorSummary;
use App\Models\SensorHistory;
use App\Models\Pattern;

use App\Services\Sensor\SensorContextService;
use Carbon\Carbon;

/**
 * Update sensor_summaries (avg / max / min CT) per sensor per jam kerja.
 */
class SensorSummaryService
{
    public function __construct(
        private SensorContextService $context       // shift, jam kerja, pattern aktif
    ) {}

    /**
     * Proses semua line untuk jam kerja saat ini.
     */
    public function run(): void {

        // 1. Waktu sekarang
        $now  = Carbon::now();
        $time = $now->format('H:i:s');

        // 2. Shift & jam kerja aktif, di luar jam kerja → skip
        $shift = $this->context->currentShift($time);
        $workHour = $this->context->currentWorkHour($time);

        if (!$shift || !$workHour) {
            return;
        }

        // 3. Rentang jam shift (awal jam ke-1 s/d akhir jam terakhir; shift malam melewati tengah malam)
        $window = $this->context->shiftWindow($shift, $now);

        // 4. Proses per line
        foreach (Line::all() as $line) {
            $this->summarizeLine($line->id, $window, $workHour);
        }
    }

    /**
     * Buat / update summary jam ini untuk semua sensor di pattern aktif.
     */
    /**
     * @param  array{0: Carbon, 1: Carbon}  $window  rentang jam shift berjalan
     */
    private function summarizeLine(int $lineId, array $window, int $workHour): void
    {
        // 1. Pattern aktif line ini
        $pattern = $this->context->currentPattern($lineId);

        if (!$pattern) {
            return;
        }

        $sensors = Pattern::query()->find($pattern, ['*'])->sensors;

        foreach ($sensors as $sensor) {

            // 2. Summary jam ini untuk sensor ini
            $summary = SensorSummary::query()->select(['id','work_hour_id', 'pattern_id', 'sensor_id', 'line_id', 'average', 'maximal', 'minimal'])
                                    ->whereBetween('created_at', $window)
                                    ->where('work_hour_id', '=', $workHour, 'and')
                                    ->where('pattern_id', '=', $pattern, 'and')
                                    ->where('sensor_id', '=', $sensor->id, 'and')
                                    ->where('line_id', '=', $lineId, 'and')
                                    ->first();

            // 3. Belum ada → buat baris kosong (diisi di run berikutnya)
            if (!$summary) {

                SensorSummary::query()->create(
                    [
                        'work_hour_id' => $workHour,
                        'pattern_id'   => $pattern,
                        'sensor_id'    => $sensor->id,
                        'line_id'      => $lineId,
                        'average'      => null,
                        'maximal'      => null,
                        'minimal'      => null
                    ]
                );
            } else {

                // 4. Sudah ada → hitung avg / max / min dari history status OK
                $summaryId = $summary->id;

                $datas = SensorHistory::query()->whereBetween('time', $window)
                                      ->where('sensor_summary_id', '=', $summaryId, 'and')
                                      ->where('status', '=', 1, 'and')
                                      ->pluck('duration');

                $dataAvg = $datas->avg();
                $dataMax = $datas->max();
                $dataMin = $datas->min();

                $summary->update([
                    'average'      => $dataAvg,
                    'maximal'      => $dataMax,
                    'minimal'      => $dataMin
                ]);
            }
        }
    }
}
