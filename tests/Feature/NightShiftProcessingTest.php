<?php

namespace Tests\Feature;

use App\Models\Pattern;
use App\Models\PatternHistory;
use App\Models\Shift;
use App\Models\WorkHour;
use App\Services\Sensor\CompletingDataService;
use App\Services\Sensor\SensorContextService;
use App\Services\Sensor\SensorSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shift malam (melewati tengah malam): jam kerja dikenali dan scheduler melengkapi datanya.
 * Memakai shift & jam kerja hasil seeder; baris uji dibuat di dalam transaksi lalu dibatalkan.
 */
class NightShiftProcessingTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Shift yang jam kerjanya melewati tengah malam (mis. 20:00–07:30) + jam kerja 23:00–00:30. */
    private function nightShift(): array
    {
        $crossing = WorkHour::query()->whereColumn('time_start', '>', 'time_end')->first();

        if (!$crossing) {
            $this->markTestSkipped('Butuh jam kerja yang melewati tengah malam (jalankan seeder).');
        }

        return [Shift::query()->findOrFail($crossing->shift_id), $crossing];
    }

    public function test_work_hour_crossing_midnight_is_recognised(): void
    {
        [$shift, $crossing] = $this->nightShift();
        $context = app(SensorContextService::class);

        // Sebelum dan sesudah tengah malam di dalam jam kerja yang sama
        foreach (['23:59:00', '00:01:00'] as $time) {
            $this->assertSame($crossing->id, $context->currentWorkHour($time), "jam kerja pada $time");
            $this->assertSame($shift->id, $context->currentShift($time), "shift pada $time");
        }
    }

    public function test_shift_window_spans_midnight(): void
    {
        [$shift] = $this->nightShift();
        $context  = app(SensorContextService::class);
        $boundary = $context->shiftBoundary($shift->id);

        $expected = [
            Carbon::parse("2030-01-15 {$boundary['first_start']}"),
            Carbon::parse("2030-01-16 {$boundary['last_end']}"),
        ];

        // Sebelum tengah malam, sesudah tengah malam, dan menjelang akhir shift: rentang yang sama
        foreach (['2030-01-15 21:15:00', '2030-01-16 01:00:00', '2030-01-16 07:15:00'] as $at) {
            [$start, $end] = $context->shiftWindow($shift->id, Carbon::parse($at));
            $this->assertEquals($expected[0], $start, "awal shift pada $at");
            $this->assertEquals($expected[1], $end, "akhir shift pada $at");
        }
    }

    public function test_scheduler_completes_and_summarises_night_shift_across_midnight(): void
    {
        [$shift] = $this->nightShift();

        $lineId  = (int) $shift->line_id;
        $pattern = Pattern::query()->with('sensors')->find(PatternHistory::query()->where('line_id', $lineId)->latest()->value('pattern_id'));

        if (!$pattern || $pattern->sensors->isEmpty()) {
            $this->markTestSkipped('Butuh pattern aktif dengan sensor pada line shift malam.');
        }

        $sensor = $pattern->sensors->first();
        $cycle  = max((int) $sensor->pivot->cycle, 1);
        $gap    = (int) ceil((float) $pattern->cycle_time) * $cycle;   // selisih yang menghasilkan CT normal
        $ct     = $gap / $cycle;

        // Tiga deteksi melintasi tengah malam, belum diolah (seperti hasil insert Node-RED)
        $times = ['2030-01-15 23:58:00', Carbon::parse('2030-01-15 23:58:00')->addSeconds($gap), Carbon::parse('2030-01-15 23:58:00')->addSeconds($gap * 2)];
        foreach ($times as $time) {
            DB::table('sensor_histories')->insert([
                'line_id' => $lineId, 'sensor_id' => $sensor->id, 'time' => $time,
                'created_at' => $time, 'updated_at' => $time,
            ]);
        }

        // Scheduler berjalan setelah tengah malam: summary dibuat, data dilengkapi, lalu summary dihitung
        Carbon::setTestNow(Carbon::parse('2030-01-16 00:05:00'));
        app(SensorSummaryService::class)->run();
        app(CompletingDataService::class)->run();
        app(SensorSummaryService::class)->run();

        $rows = DB::table('sensor_histories')->where('sensor_id', $sensor->id)
            ->whereBetween('time', ['2030-01-15 23:00:00', '2030-01-16 01:00:00'])
            ->orderBy('time')->get();

        $this->assertNull($rows[0]->duration, 'deteksi pertama shift tidak punya cycle time');
        $this->assertEqualsWithDelta($ct, $rows[1]->duration, 0.001);
        $this->assertEqualsWithDelta($ct, $rows[2]->duration, 0.001);
        $this->assertSame($pattern->id, (int) $rows[2]->pattern_id);
        $this->assertNotNull($rows[2]->sensor_summary_id, 'terhubung ke ringkasan jam berjalan');

        $summary = DB::table('sensor_summaries')->find($rows[2]->sensor_summary_id);
        $this->assertEqualsWithDelta($ct, $summary->average, 0.001, 'rata-rata per jam terisi');
    }
}
