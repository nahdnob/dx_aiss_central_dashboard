<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\LinePerformance;
use App\Models\Ncd;
use App\Models\User;
use App\Services\Dashboard\BestRecordService;
use App\Services\Dashboard\LinePerformanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Best Record (NCD) & Line Performance terpisah per line: dashboard hanya ambil data line terpilih,
 * menu CRUD tidak bisa edit / hapus data line lain. Data uji di-rollback (DatabaseTransactions).
 */
class PerLineRecordsTest extends TestCase
{
    use DatabaseTransactions;

    private Line $lineA;
    private Line $lineB;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Butuh 2 line
        $lines = Line::query()->orderBy('id')->take(2)->get();
        if ($lines->count() < 2) {
            $this->markTestSkipped('Butuh minimal 2 line.');
        }
        [$this->lineA, $this->lineB] = [$lines[0], $lines[1]];

        // 2. Data uji terpisah per line (data lama dikosongkan, di-rollback setelah test)
        Ncd::query()->delete();
        LinePerformance::query()->delete();

        Ncd::query()->create(['line_id' => $this->lineA->id, 'date' => '2026-01-05', 'claim' => 'Claim A', 'action' => 'Action A']);
        Ncd::query()->create(['line_id' => $this->lineB->id, 'date' => '2026-03-02', 'claim' => 'Claim B', 'action' => 'Action B']);

        LinePerformance::query()->create(['line_id' => $this->lineA->id, 'month' => 'January', 'year' => '2026', 'target' => 80, 'actual' => 81]);
        LinePerformance::query()->create(['line_id' => $this->lineB->id, 'month' => 'March', 'year' => '2026', 'target' => 90, 'actual' => 70]);
    }

    private function asLeaderOn(Line $line): static
    {
        $user = User::query()->create([
            'name' => 'Leader Test', 'npk' => 'test-leader-' . uniqid(), 'role' => 'leader', 'password' => 'secret123',
        ]);

        return $this->actingAs($user)->withSession(['selected_line_id' => $line->id, 'selected_line_name' => $line->name]);
    }

    public function test_dashboard_services_return_selected_line_only(): void
    {
        // 1. Best record: NCD terakhir line masing-masing
        $best = app(BestRecordService::class);
        $this->assertSame('2026-01-05', $best->get($this->lineA->id)['last_day']->toDateString());
        $this->assertSame('2026-03-02', $best->get($this->lineB->id)['last_day']->toDateString());

        // 2. Line performance: hanya data line tsb
        $perf = app(LinePerformanceService::class);
        $this->assertSame(['January'], $perf->get($this->lineA->id)['linePerformances']->pluck('month')->all());
        $this->assertSame(['March'], $perf->get($this->lineB->id)['linePerformances']->pluck('month')->all());

        // 3. Belum pilih line → kosong
        $this->assertNull($best->get(null)['day_count']);
        $this->assertTrue($perf->get(null)['linePerformances']->isEmpty());
    }

    public function test_line_without_data_shows_empty_state(): void
    {
        Ncd::query()->where('line_id', $this->lineA->id)->delete();
        LinePerformance::query()->where('line_id', $this->lineA->id)->delete();

        $this->asLeaderOn($this->lineA)->get('/')
            ->assertOk()
            ->assertSee('No claim data for this line')
            ->assertSee('No line performance data for this line')
            ->assertDontSee('02 Mar 2026');
    }

    public function test_crud_cannot_touch_other_line_data(): void
    {
        $ncdB  = Ncd::query()->where('line_id', $this->lineB->id)->firstOrFail();
        $perfB = LinePerformance::query()->where('line_id', $this->lineB->id)->firstOrFail();

        // 1. List hanya line terpilih
        $this->asLeaderOn($this->lineA)->get(route('best-records.index'))->assertOk()->assertDontSee('Claim B');

        // 2. Edit / update / hapus data line lain → 404
        $this->asLeaderOn($this->lineA)->get(route('line-performance.edit', $perfB->id))->assertNotFound();
        $this->asLeaderOn($this->lineA)
            ->put(route('line-performance.update', $perfB->id), ['month' => 'April', 'year' => '2026', 'target' => '1', 'actual' => '1'])
            ->assertNotFound();
        $this->asLeaderOn($this->lineA)->delete(route('line-performance.destroy', $perfB->id))->assertNotFound();

        $this->asLeaderOn($this->lineA)
            ->put(route('best-records.update', $ncdB->id), ['date' => '2026-04-01', 'claim' => 'X', 'action' => 'X'])
            ->assertNotFound();
        $this->asLeaderOn($this->lineA)->delete(route('best-records.destroy', $ncdB->id))->assertNotFound();

        // 3. Data line lain tetap utuh
        $this->assertSame('Claim B', $ncdB->fresh()->claim);
        $this->assertSame('March', $perfB->fresh()->month);

        // 4. Update di line sendiri tetap jalan, line_id tidak bisa dipindah lewat request
        $ncdA = Ncd::query()->where('line_id', $this->lineA->id)->firstOrFail();
        $this->asLeaderOn($this->lineA)
            ->put(route('best-records.update', $ncdA->id), ['date' => '2026-01-06', 'claim' => 'Claim A2', 'action' => 'X', 'line_id' => $this->lineB->id])
            ->assertRedirect(route('best-records.index'));
        $this->assertSame($this->lineA->id, $ncdA->fresh()->line_id);
        $this->assertSame('Claim A2', $ncdA->fresh()->claim);
    }
}
