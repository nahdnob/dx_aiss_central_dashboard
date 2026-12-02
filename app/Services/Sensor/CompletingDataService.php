<?php

namespace App\Services\Sensor;

use App\Models\Line;
use App\Models\Pattern;
use App\Models\SensorHistory;
use App\Models\SensorSummary;

use App\Services\Sensor\SensorContextService;
use App\Services\Sensor\SensorLimitService;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Lengkapi sensor_histories: hitung duration (CT) & status OK / NG dari selisih pembacaan.
 */
class CompletingDataService
{
    public function __construct(
        private SensorContextService $context,      // shift, jam kerja, pattern aktif
        private SensorLimitService $limit           // UCL / LCL
    ) {}

    /**
     * Proses semua line untuk shift & jam kerja saat ini.
     */
    public function run(): void
    {
        // 1. Waktu & tanggal produksi
        $now  = now();
        $time = $now->format('H:i:s');
        $date = production_date($now);

        // 2. Shift & jam kerja aktif, di luar jam kerja → skip
        $shift    = $this->context->currentShift($time);
        $workHour = $this->context->currentWorkHour($time);

        if (!$shift || !$workHour) {
            Log::warning('[SENSOR][SKIP_CONTEXT]', compact('shift', 'workHour'));
            return;
        }

        // 3. Batas jam shift (awal jam ke-1 s/d akhir jam terakhir)
        $hour = $this->context->shiftBoundary($shift);

        // 4. Proses per line
        foreach (Line::all() as $line) {
            $this->processLine($line->id, $date, $hour, $workHour);
        }
    }

    /**
     * Hitung duration untuk semua sensor di pattern aktif line ini.
     */
    private function processLine(int $lineId, string $date, array $hour, int $workHour): void
    {
        // 1. Pattern aktif + UCL / LCL
        $patternId = $this->context->currentPattern($lineId);

        if (!$patternId) {
            Log::warning('[SENSOR][SKIP_CONTEXT]', ['line_id' => $lineId, 'reason' => 'no_active_pattern']);
            return;
        }

        $limit = $this->limit->get($patternId);

        $sensors = Pattern::query()->findOrFail($patternId, ['*'])->sensors;

        foreach ($sensors as $sensor) {

            // 2. Summary jam ini (untuk relasi sensor_summary_id)
            $summaryId = SensorSummary::query()->whereBetween(
                    'created_at',
                    [$date.' '.$hour['first_start'], $date.' '.$hour['last_end']],
                    'and',
                    false
                )
                ->where([
                    'work_hour_id' => $workHour,
                    'pattern_id'   => $patternId,
                    'sensor_id'    => $sensor->id,
                    'line_id'      => $lineId,
                ])
                ->value('id');

            // 3. Pembacaan sensor dalam shift ini, urut waktu
            $histories = SensorHistory::query()->where('sensor_id', '=', $sensor->id, 'and')
                                      ->where('line_id', $lineId)
                                      ->whereBetween('time', [
                                          $date.' '.$hour['first_start'],
                                          $date.' '.$hour['last_end'],
                                      ], 'and', false)
                                      ->orderBy('time', 'asc')
                                      ->get();

            if ($histories->count() < 2) {
                continue;
            }

            // 4. Duration per record = selisih dengan record sebelumnya
            for ($i = 1; $i < $histories->count(); $i++) {

                // 4.1 Skip yang sudah dihitung
                if (!is_null($histories[$i]->duration)) {
                    continue;
                }

                $prev = Carbon::parse($histories[$i - 1]->time);
                $curr = Carbon::parse($histories[$i]->time);

                $diff = $prev->diffInSeconds($curr);

                // 4.2 Skip gap terlalu besar (> 3× UCL × cycle, mis. line berhenti)
                $cycle = (int) $sensor->pivot->cycle;

                if ($diff > ($limit['ucl'] * $cycle * 3)) {
                    continue;
                }

                // 4.3 Duration per pcs & status (1 = dalam LCL..UCL)
                $duration = $diff / $cycle;

                $status = ($duration < $limit['lcl'] || $duration > $limit['ucl']) ? 0 : 1;

                // 4.4 Simpan
                $histories[$i]->update([
                    'sensor_summary_id' => $summaryId,
                    'pattern_id'        => $patternId,
                    'duration'          => $duration,
                    'status'            => $status,
                ]);

                Log::info('[SENSOR][UPDATED]', [
                    'line_id'    => $lineId,
                    'sensor_id'  => $sensor->id,
                    'history_id' => $histories[$i]->id,
                    'duration'   => $duration,
                    'cycle'      => $cycle,
                    'status'     => $status,
                ]);
            }
        }
    }
}
