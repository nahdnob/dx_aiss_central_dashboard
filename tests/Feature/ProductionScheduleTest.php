<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Sync product in & out harus satu jadwal berurutan (app:sync-production),
 * bukan dua jadwal paralel yang saling deadlock di product_ins.
 */
class ProductionScheduleTest extends TestCase
{
    private function scheduledCommands(): array
    {
        return collect(app(Schedule::class)->events())
            ->map(fn ($event) => $event->command)
            ->filter()
            ->values()
            ->all();
    }

    public function test_product_sync_runs_as_one_sequential_job(): void
    {
        $commands = implode("\n", $this->scheduledCommands());

        $this->assertStringContainsString('app:sync-production', $commands);
        $this->assertStringNotContainsString('app:sync-product-in', $commands);
        $this->assertStringNotContainsString('app:sync-product-out', $commands);
    }
}
