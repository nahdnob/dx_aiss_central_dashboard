<?php

namespace Tests\Feature;

use App\Console\Commands\Evaluation\EvaluationCommand;
use App\Models\Pattern;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Alat uji evaluate:* dengan data rekaan yang hasilnya dihitung manual.
 * Semua baris dibuat di dalam transaksi dan dibatalkan setelah test.
 */
class EvaluationCommandsTest extends TestCase
{
    use DatabaseTransactions;

    private const FROM = '2030-01-15 07:59:00';
    private const TO   = '2030-01-15 08:10:00';

    /**
     * Satu sensor, pattern LCL 25 / UCL 35, cycle 1 (batas line berhenti = 3 × 35 = 105 s):
     *  08:00:00 kosong            → wajar (deteksi pertama)
     *  08:00:30 30 s, normal      → benar
     *  08:00:50 kosong            → seharusnya terisi (selisih 20 s)
     *  08:04:00 kosong            → wajar (selisih 190 s > 105 s, line berhenti)
     *  08:04:40 40 s, normal      → durasi benar, status salah (40 > UCL 35)
     */
    private function seedSample(): array
    {
        $pattern = Pattern::query()->with('sensors')
            ->where('min_time', 25)->where('max_time', 35)
            ->whereHas('sensors')
            ->first();

        if (!$pattern) {
            $this->markTestSkipped('Butuh pattern dengan LCL 25 dan UCL 35 (jalankan seeder).');
        }

        $sensor = $pattern->sensors->first(fn ($s) => (int) $s->pivot->cycle === 1)
            ?? $this->markTestSkipped('Butuh sensor dengan cycle 1 pada pattern tersebut.');

        $rows = [
            ['08:00:00', null, null, null, null],
            ['08:00:30', 30, 1, 5, 45],
            ['08:00:50', null, null, null, null],
            ['08:04:00', null, null, null, null],
            ['08:04:40', 40, 1, 3, 55],
        ];

        foreach ($rows as [$clock, $duration, $status, $insertDelay, $completeDelay]) {
            $time = "2030-01-15 $clock";
            DB::table('sensor_histories')->insert([
                'line_id'    => $pattern->line_id,
                'sensor_id'  => $sensor->id,
                'pattern_id' => $pattern->id,
                'time'       => $time,
                'duration'   => $duration,
                'status'     => $status ?? 1,          // default kolom; baris tanpa durasi tidak dicek statusnya
                'created_at' => date('Y-m-d H:i:s', strtotime($time) + ($insertDelay ?? 1)),
                'updated_at' => date('Y-m-d H:i:s', strtotime($time) + ($completeDelay ?? 1)),
            ]);
        }

        return ['--line' => $pattern->line_id, '--from' => self::FROM, '--to' => self::TO];
    }

    public function test_completeness_separates_expected_gaps_from_missing_and_wrong_status(): void
    {
        $this->artisan('evaluate:completeness', $this->seedSample())
            ->expectsOutputToContain('66,7% baris lengkap (2 dari 3), durasi sesuai 100,0%, status sesuai 50,0%')
            ->assertSuccessful();
    }

    public function test_latency_uses_created_and_updated_at_against_detection_time(): void
    {
        // Jeda lengkap 45 s dan 55 s → rata-rata 50 s, maks 55 s, + 60 s muat ulang = 115 s
        $this->artisan('evaluate:latency', $this->seedSample())
            ->expectsOutputToContain('jeda sampai data lengkap rata-rata 50,0 s')
            ->expectsOutputToContain('jeda tampil maksimum ≈ 115 s')
            ->assertSuccessful();
    }

    public function test_acquisition_compares_unique_rows_with_plc_counts(): void
    {
        $options = $this->seedSample();
        $sensorId = DB::table('sensor_histories')->where('time', '2030-01-15 08:00:00')->value('sensor_id');

        // Satu baris ganda: waktu sama dengan deteksi pertama
        DB::table('sensor_histories')->insert([
            'line_id' => $options['--line'], 'sensor_id' => $sensorId, 'time' => '2030-01-15 08:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 6 baris (5 unik + 1 ganda) dibanding PLC 6 → selisih unik − PLC = −1
        $this->artisan('evaluate:acquisition', $options + ['--plc' => "$sensorId=6"])
            ->expectsOutputToContain('6 baris MySQL, 1 baris ganda, total hitungan PLC 6, total selisih mutlak 1')
            ->assertSuccessful();
    }

    public function test_accuracy_compares_manual_time_study_per_pos(): void
    {
        $options = $this->seedSample();
        $pos = Pattern::query()->find(DB::table('sensor_histories')->where('time', '2030-01-15 08:00:30')->value('pattern_id'))
            ->sensors->firstWhere('id', DB::table('sensor_histories')->where('time', '2030-01-15 08:00:30')->value('sensor_id'))
            ->pivot->pos;

        // Sistem: 30 dan 40 → rata-rata 35. Manual: 34, 36, 36,5 → rata-rata 35,5 → selisih 1,41%
        $file = tempnam(sys_get_temp_dir(), 'ts');
        file_put_contents($file, "pos;ct\n$pos;34\nPOS $pos;36\n$pos;36,5\n");

        $this->artisan('evaluate:accuracy', $options + ['--manual' => $file])
            ->expectsOutputToContain('rata-rata selisih 1,41% terhadap time study manual pada 1 POS (3 siklus manual), di bawah ambang 5%')
            ->assertSuccessful();

        unlink($file);
    }

    public function test_stats_percentiles(): void
    {
        $s = EvaluationCommand::stats([10, 1, 9, 2, 8, 3, 7, 4, 6, 5]);

        $this->assertSame(10, $s['n']);
        $this->assertEqualsWithDelta(5.5, $s['mean'], 1e-9);
        $this->assertEqualsWithDelta(5.5, $s['median'], 1e-9);
        $this->assertEqualsWithDelta(9.55, $s['p95'], 1e-9);
        $this->assertSame(['n' => 0, 'mean' => null, 'median' => null, 'p95' => null, 'min' => null, 'max' => null], EvaluationCommand::stats([]));
    }
}
