<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class PublicDashboardLoginTest extends TestCase
{
    public function test_guest_sees_dashboard_with_login_modal_and_user_sidebar(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('id="login-modal"', false)
            ->assertSee('data-modal-open="login-modal"', false)
            ->assertDontSee(route('best-records.index'))
            ->assertDontSee(route('users.index'));
    }

    public function test_old_dashboards_url_redirects_home(): void
    {
        $this->get('/dashboards')->assertRedirect('/');
    }

    public function test_guest_on_protected_page_is_sent_home_with_login_modal(): void
    {
        $this->get('/best-records')
            ->assertRedirect(route('dashboards.index', ['login' => 1]));
    }

    public function test_invalid_login_returns_json_error(): void
    {
        $this->postJson(route('login'), ['npk' => '__no_such_npk__', 'password' => 'x'])
            ->assertStatus(401)
            ->assertJson(['success' => false]);

        $this->assertGuest();
    }

    public function test_leader_sees_management_sidebar_without_login_modal(): void
    {
        $leader = new User(['name' => 'Leader', 'npk' => 'leader-1', 'role' => 'leader']);

        $this->actingAs($leader)
            ->get('/')
            ->assertOk()
            ->assertSee(route('best-records.index'))
            ->assertDontSee(route('users.index'))
            ->assertDontSee('id="login-modal"', false);
    }

    public function test_logout_keeps_selected_line(): void
    {
        $leader = new User(['name' => 'Leader', 'npk' => 'leader-1', 'role' => 'leader']);

        $this->actingAs($leader)
            ->withSession(['selected_line_id' => 1, 'selected_line_name' => 'LINE A'])
            ->post(route('logout'))
            ->assertRedirect(route('dashboards.index'))
            ->assertSessionHas('selected_line_id', 1);

        $this->assertGuest();
    }
}
