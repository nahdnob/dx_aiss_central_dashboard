<?php

namespace Tests\Feature;

use App\Models\Line;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Request dashboard tidak boleh menulis ke product_ins, agar tidak bentrok (deadlock)
 * dengan sync terjadwal. Penulisan hanya oleh command sync di dalam ProductWriteLock.
 */
class DashboardReadOnlyTest extends TestCase
{
    public function test_dashboard_and_wip_table_do_not_write_product_ins(): void
    {
        $line = Line::orderBy('id')->first();
        if (!$line) {
            $this->markTestSkipped('Tidak ada data line.');
        }

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(update|insert|delete)\b.*product_ins/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $session = ['selected_line_id' => $line->id, 'selected_line_name' => $line->name];

        $this->withSession($session)->get('/')->assertOk();
        $this->withSession($session)->get(route('products.fetchTable'))->assertOk();
        $this->withSession($session)->get(route('products.fetchWip'))
            ->assertOk()
            ->assertJsonStructure(['table', 'sync']);

        $this->assertSame([], $writes);
    }
}
