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

        // 1. Jam & tanggal sekarang
        $now  = Carbon::now()->format('H:i:s');
        $date = now()->format('Y-m-d');

        // 2. Shift & jam kerja aktif, di luar jam kerja → skip
        $shift = $this->context->currentShift($now);
        $workHour = $this->context->currentWorkHour($now);

        if (!$shift || !$workHour) {
            return;
        }

        // 3. Jam kerja pertama & terakhir shift ini
        $first = WorkHour::query()->where('shift_id', '=', $shift, 'and')->orderBy('id', 'asc')->first();
        $last  = WorkHour::query()->where('shift_id', '=', $shift, 'and')->orderBy('id', 'desc')->first();

        $hour = [
            'first_id'   => $first->id,
            'first_start'=> $first->time_start,
            'first_end'  => $first->time_end,
            'last_id'    => $last->id,
            'last_start' => $last->time_start,
            'last_end'   => $last->time_end,
        ];

        // 4. Proses per line
        foreach (Line::all() as $line) {
            $this->summarizeLine($line->id, $date, $hour, $workHour);
        }
    }

    /**
     * Buat / update summary jam ini untuk semua sensor di pattern aktif.
     */
    private function summarizeLine(int $lineId, string $date, array $hour, int $workHour): void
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
                                    ->whereBetween('created_at', [$date . ' ' . $hour['first_start'], $date . ' ' . $hour['last_end']], 'and', false)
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

                $datas = SensorHistory::query()->whereBetween('time', [$date . ' ' . $hour['first_start'], $date . ' ' . $hour['last_end']], 'and', false)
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
