<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\User;
use Tests\TestCase;

class DocumentRoutesTest extends TestCase
{
    /** Halaman dokumen bisa dibuka semua role; 'user' adalah role terendah yang diizinkan. */
    private function signedInWithLine(): static
    {
        $lineId = Line::query()->value('id');

        if (!$lineId) {
            $this->markTestSkipped('Butuh minimal satu Line di database (jalankan seeder).');
        }

        $user = new User([
            'name'     => 'Operator',
            'npk'      => 'user-1',
            'role'     => 'user',
            'password' => 'password',
        ]);

        return $this->actingAs($user)->withSession(['selected_line_id' => $lineId]);
    }

    public function test_dasg_index_loads_successfully(): void
    {
        $this->signedInWithLine()->get('/dasgs')->assertOk();
    }

    public function test_risk_assessment_index_loads_successfully(): void
    {
        $this->signedInWithLine()->get('/risk-assessments')->assertOk();
    }

    public function test_sop_index_loads_successfully(): void
    {
        $this->signedInWithLine()->get('/sops')->assertOk();
    }

    public function test_machines_index_loads_successfully(): void
    {
        $this->signedInWithLine()->get('/machines')->assertOk();
    }

    public function test_document_pages_redirect_guests_to_login(): void
    {
        foreach (['/dasgs', '/risk-assessments', '/sops', '/machines'] as $uri) {
            $this->get($uri)->assertRedirect(route('dashboards.index', ['login' => 1]));
        }
    }

    public function test_document_pages_require_a_selected_line(): void
    {
        $user = new User(['name' => 'Operator', 'npk' => 'user-1', 'role' => 'user', 'password' => 'password']);

        foreach (['/dasgs', '/risk-assessments', '/sops', '/machines'] as $uri) {
            $this->actingAs($user)->get($uri)->assertRedirect(route('dashboards.index'));
        }
    }

    public function test_dashboards_redirects_to_login_if_unauthenticated(): void
    {
        $this->get('/dashboards')->assertRedirect('/');
    }
}
