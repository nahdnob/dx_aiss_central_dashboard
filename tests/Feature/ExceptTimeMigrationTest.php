<?php

namespace Tests\Feature;

use App\Models\Pattern;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Migration konversi except_time: nilai lama (batas bawah, ≤ LCL) jadi batas atas ≥ UCL.
 */
class ExceptTimeMigrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_old_lower_bound_values_become_upper_bound(): void
    {
        $pattern = Pattern::query()->first();

        if (!$pattern) {
            $this->markTestSkipped('Butuh minimal satu pattern (jalankan seeder).');
        }

        // Nilai arti lama (10 s, di bawah LCL) & pattern dengan UCL > 120 & tanpa batas (0)
        $pattern->replicate(['name'])->forceFill(['name' => 'T-OLD', 'max_time' => 30, 'except_time' => 10])->save();
        $pattern->replicate(['name'])->forceFill(['name' => 'T-HIGH', 'max_time' => 150, 'cycle_time' => 140, 'min_time' => 130, 'except_time' => 10])->save();
        $pattern->replicate(['name'])->forceFill(['name' => 'T-ZERO', 'max_time' => 30, 'except_time' => 0])->save();
        $pattern->replicate(['name'])->forceFill(['name' => 'T-OK', 'max_time' => 30, 'except_time' => 60])->save();

        (require database_path('migrations/7427_03_01_000004_convert_except_time_to_upper_bound.php'))->up();

        $this->assertEquals(120, Pattern::where('name', 'T-OLD')->value('except_time'));
        $this->assertEquals(150, Pattern::where('name', 'T-HIGH')->value('except_time'));
        $this->assertEquals(0, Pattern::where('name', 'T-ZERO')->value('except_time'));
        $this->assertEquals(60, Pattern::where('name', 'T-OK')->value('except_time'));
    }
}
