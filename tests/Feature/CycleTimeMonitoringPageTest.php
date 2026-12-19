<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\SensorHistory;
use App\Models\User;
use App\Services\CycleTime\FilterService;
use Tests\TestCase;

class CycleTimeMonitoringPageTest extends TestCase
{
    private function leaderOnDataLine(): static
    {
        // Line yang punya data cycle time terbaru (fallback: line pertama)
        $line = Line::find(SensorHistory::latest('time')->value('line_id')) ?? Line::orderBy('id')->first();
        if (!$line) {
            $this->markTestSkipped('Tidak ada data line.');
        }

        return $this->actingAs(new User(['name' => 'Leader', 'npk' => 'leader-1', 'role' => 'leader']))
            ->withSession(['selected_line_id' => $line->id, 'selected_line_name' => $line->name]);
    }

    public function test_monitoring_page_shows_live_and_analysis_sections(): void
    {
        $this->leaderOnDataLine()
            ->get(route('cycletimes.monitoring.index'))
            ->assertOk()
            ->assertSeeInOrder(['Live Data', 'Real-time Performance Chart', 'Recent Activity Log', 'Cycle Time Trend', 'Data Analysis'])
            ->assertDontSee('Candlestick');
    }

    public function test_live_endpoint_returns_all_live_slots(): void
    {
        $res = $this->leaderOnDataLine()
            ->get(route('cycletimes.monitoring.live'))
            ->assertOk()
            ->assertJsonStructure(['mode', 'realtime', 'activity', 'trend']);

        $this->assertStringContainsString('Real-time Performance Chart', $res->json('realtime'));
        $this->assertStringContainsString('Recent Activity Log', $res->json('activity'));
        $this->assertStringContainsString('Cycle Time Trend', $res->json('trend'));
        // Partial tidak boleh berisi script inline yang tidak akan jalan setelah innerHTML
        $this->assertStringNotContainsString('new CdnChart', $res->json('trend'));
    }

    public function test_monitoring_page_renders_with_explicit_filter(): void
    {
        $this->leaderOnDataLine()
            ->get(route('cycletimes.monitoring.index', ['date' => now()->toDateString(), 'shift_id' => 1]))
            ->assertOk()
            ->assertSee('Historical Report');
    }

    public function test_analysis_shows_qty_vs_ct_and_per_pos_stats_when_data_exists(): void
    {
        $latest = SensorHistory::whereNotNull('pattern_id')->latest('time')->first();
        if (!$latest) {
            $this->markTestSkipped('Tidak ada data cycle time.');
        }

        // Tanggal & shift dari data terakhir, dengan logika yang sama seperti halaman (data bisa di shift malam)
        [$date, $shiftId] = app(FilterService::class)->resolve($latest->pattern_id, null, null);

        $this->leaderOnDataLine()
            ->get(route('cycletimes.monitoring.index', [
                'date'       => $date,
                'shift_id'   => $shiftId,
                'pattern_id' => $latest->pattern_id,
            ]))
            ->assertOk()
            ->assertSee(['Qty In (Product In)', 'CT vs Qty', 'Statistics per POS', 'Bottleneck', 'Hourly Average']);
    }

    public function test_dashboard_has_no_candlestick(): void
    {
        $this->leaderOnDataLine()
            ->get('/')
            ->assertOk()
            ->assertDontSee('Candlestick');
    }
}
