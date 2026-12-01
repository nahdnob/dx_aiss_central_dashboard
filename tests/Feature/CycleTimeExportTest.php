<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\SensorHistory;
use App\Models\User;
use Tests\TestCase;

class CycleTimeExportTest extends TestCase
{
    private function leader(): static
    {
        $line = Line::find(SensorHistory::latest('time')->value('line_id')) ?? Line::orderBy('id')->first();
        if (!$line) {
            $this->markTestSkipped('Tidak ada data line.');
        }

        return $this->actingAs(new User(['name' => 'Leader', 'npk' => 'leader-1', 'role' => 'leader']))
            ->withSession(['selected_line_id' => $line->id, 'selected_line_name' => $line->name]);
    }

    private function params(): array
    {
        $latest = SensorHistory::whereNotNull('pattern_id')->latest('time')->first();

        return [
            'date'       => $latest ? \Carbon\Carbon::parse($latest->time)->toDateString() : now()->toDateString(),
            'shift_id'   => 1,
            'pattern_id' => $latest?->pattern_id,
        ];
    }

    public function test_csv_export_uses_english_headers(): void
    {
        $csv = $this->leader()->get(route('cycletimes.monitoring.export-csv', $this->params()))
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith('Time,Pattern,POS,"Duration (s)",Status', $csv);
    }

    public function test_pdf_export_is_in_english(): void
    {
        $this->leader()->get(route('cycletimes.monitoring.export-pdf', $this->params()))
            ->assertOk()
            ->assertSee(['Cycle Time Monitoring Report', 'Date', 'Pattern', 'Duration (s)', 'Print PDF'])
            ->assertDontSee(['Laporan', 'Tanggal', 'Durasi', 'Cetak']);
    }
}
