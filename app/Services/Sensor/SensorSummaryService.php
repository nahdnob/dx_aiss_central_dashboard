<?php

namespace App\Services\Sensor;

use App\Models\Line;
use App\Models\SensorSummary;
use App\Models\SensorHistory;
use App\Models\WorkHour;
use App\Models\Pattern;

use App\Services\Sensor\SensorContextService;
use Carbon\Carbon;

/**
 * Mengisi sensor_summaries: avg / max / min CT per sensor per jam kerja.
 *
 * Alur:
 *  1. run()            → resolve shift, jam kerja & rentang shift aktif,
 *                        lalu panggil summarizeLine() per line.
 *  2. summarizeLine()  → per sensor di pattern aktif:
 *                        belum ada summary → buat record kosong,
 *                        sudah ada         → hitung avg / max / min dari
 *                                            history status OK.
 *
 * Catatan:
 *  - Record history ditautkan ke summary oleh CompletingDataService.
 *  - Shift malam (lewat 00:00) didukung via shiftWindow().
 */
class SensorSummaryService
{
    /**
     * Dependency injection
     */
    public function __construct(
        private SensorContextService $context       // shift, jam kerja & pattern aktif
    ) {}

    /**
     * Entry point: proses semua line pada jam kerja aktif.
     */
    public function run(?Carbon $now = null): void {

        // 1. Waktu acuan (H:i:s)
        $now  = $now ?? Carbon::now();
        $time = $now->format('H:i:s');

        // 2. Resolve shift & jam kerja aktif
        $shift = $this->context->currentShift($time);
        $workHour = $this->context->currentWorkHour($time);

        if (!$shift || !$workHour) {      // di luar jam kerja → stop
            return;
        }

        // 3. Rentang datetime shift (filter data)
        [$start, $end] = $this->context->shiftWindow($shift, $now);

        // 4. Proses per line
        foreach (Line::all() as $line) {
            $this->summarizeLine($line->id, $start, $end, $workHour);
        }
    }

    /**
     * Buat / update summary semua sensor di pattern aktif line ini.
     */
    private function summarizeLine(int $lineId, Carbon $start, Carbon $end, int $workHour): void
    {
        // 1. Pattern aktif & daftar sensor
        $pattern = $this->context->currentPattern($lineId);

        if (!$pattern) {                  // tanpa pattern aktif → skip
            return;
        }

        $sensors = Pattern::query()->find($pattern, ['*'])->sensors;

        foreach ($sensors as $sensor) {

            // 2. Summary jam kerja aktif
            $summary = SensorSummary::query()->select(['id','work_hour_id', 'pattern_id', 'sensor_id', 'line_id', 'average', 'maximal', 'minimal'])
                                    ->whereBetween('created_at', [$start, $end])
                                    ->where('work_hour_id', '=', $workHour, 'and')
                                    ->where('pattern_id', '=', $pattern, 'and')
                                    ->where('sensor_id', '=', $sensor->id, 'and')
                                    ->where('line_id', '=', $lineId, 'and')
                                    ->first();

            // 3. Belum ada → buat record kosong (diisi di run berikutnya)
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

                // 4. Sudah ada → avg / max / min dari history status OK
                $summaryId = $summary->id;

                $datas = SensorHistory::query()->whereBetween('time', [$start, $end])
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
