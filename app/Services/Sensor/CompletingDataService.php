<?php

namespace App\Services\Sensor;

// Models
use App\Models\Line;
use App\Models\Pattern;
use App\Models\SensorHistory;
use App\Models\SensorSummary;

// Services
use App\Services\Sensor\SensorContextService;
use App\Services\Sensor\SensorLimitService;

// Carbon
use Carbon\Carbon;

// Log
use Illuminate\Support\Facades\Log;

/**
 * Melengkapi raw data sensor_histories.
 *
 * Record baru (by PLC) hanya berisi time. Service ini mengisi duration (CT per pcs),
 * status (OK / NG) dan sensor_summary_id dari selisih time antar record.
 *
 * Alur:
 *  1. run()          → resolve shift, jam kerja & rentang shift aktif,
 *                      lalu panggil processLine() per line.
 *  2. processLine()  → per sensor di pattern aktif:
 *                      duration = selisih time ÷ cycle,
 *                      status   = OK jika LCL ≤ duration ≤ UCL, lalu simpan.
 *
 * Catatan:
 *  - Idempotent: record yang sudah punya duration dilewati.
 *  - Shift malam (lewat 00:00) didukung via shiftWindow().
 */
class CompletingDataService
{
    /**
     * Dependency injection
     */
    public function __construct(
        private SensorContextService $context,    // shift, jam kerja & pattern aktif
        private SensorLimitService $limit         // UCL (max_time) & LCL (min_time)
    ) {}

    /**
     * Entry point: proses semua line pada shift aktif.
     */
    public function run(?Carbon $now = null): void {

        // 1. Waktu acuan (H:i:s)
        $now  = $now ?? now();
        $time = $now->format('H:i:s');

        // 2. Resolve shift & jam kerja aktif
        $shift    = $this->context->currentShift($time);
        $workHour = $this->context->currentWorkHour($time);

        if (!$shift || !$workHour) { // di luar jam kerja → stop
            Log::warning('[SENSOR][SKIP_CONTEXT]', compact('shift', 'workHour'));
            return;
        }

        // 3. Rentang datetime shift (filter data)
        [$start, $end] = $this->context->shiftWindow($shift, $now);

        // 4. Proses per line
        foreach (Line::all() as $line) {
            $this->processLine($line->id, $start, $end, $workHour);
        }
    }

    /**
     * Hitung duration & status semua sensor di pattern aktif line.
     */
    private function processLine(int $lineId, Carbon $start, Carbon $end, int $workHour): void {

        // 1. Pattern aktif, UCL / LCL & daftar sensor
        $patternId = $this->context->currentPattern($lineId);

        if (!$patternId) { // tanpa pattern aktif → skip
            Log::warning('[SENSOR][SKIP_CONTEXT]', ['line_id' => $lineId, 'reason' => 'no_active_pattern']);
            return;
        }

        $limit   = $this->limit->get($patternId);
        $sensors = Pattern::query()->findOrFail($patternId, ['*'])->sensors;

        foreach ($sensors as $sensor) {

            // 2. Summary ID jam kerja aktif
            $summaryId = SensorSummary::query()
                ->whereBetween('created_at', [$start, $end])
                ->where([
                    'work_hour_id' => $workHour,
                    'pattern_id'   => $patternId,
                    'sensor_id'    => $sensor->id,
                    'line_id'      => $lineId,
                ])
                ->value('id');

            // 3. History sensor dalam shift (ASC)
            $histories = SensorHistory::query()
                ->where('sensor_id', $sensor->id)
                ->where('line_id', $lineId)
                ->whereBetween('time', [$start, $end])
                ->orderBy('time', 'asc')
                ->get();

            if ($histories->count() < 2) {  // min. 2 record
                continue;
            }

            // 4. Duration = time record baru − time record sebelumnya
            for ($i = 1; $i < $histories->count(); $i++) {

                // 4.1 Skip jika sudah dihitung
                if (!is_null($histories[$i]->duration)) {
                    continue;
                }

                $prev = Carbon::parse($histories[$i - 1]->time);
                $curr = Carbon::parse($histories[$i]->time);
                $diff = $prev->diffInSeconds($curr);

                // 4.2 Skip gap abnormal (> 3 × UCL × cycle), mis. line stop
                $cycle = (int) $sensor->pivot->cycle;

                if ($diff > ($limit['ucl'] * $cycle * 3)) {
                    continue;
                }

                // 4.3 Duration per pcs & status (1 = OK, 0 = NG)
                $duration = $diff / $cycle;
                $status   = ($duration < $limit['lcl'] || $duration > $limit['ucl']) ? 0 : 1;

                // 4.4 Simpan & log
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
