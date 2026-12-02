<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Line;
use App\Models\MarqueeText;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Halaman Marquee Text & Activity Log. Data uji di-rollback (DatabaseTransactions).
 */
class MarqueeAndActivityLogTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role, string $password = 'secret123'): User
    {
        return User::query()->create([
            'name'     => ucfirst($role) . ' Test',
            'npk'      => 'test-' . $role . '-' . uniqid(),
            'role'     => $role,
            'password' => $password,
        ]);
    }

    private function lineSession(): array
    {
        $line = Line::query()->firstOrFail();

        return ['selected_line_id' => $line->id, 'selected_line_name' => $line->name];
    }

    /* =====================================================================
     |  MARQUEE
     * ===================================================================== */

    public function test_marquee_page_access_by_role(): void
    {
        $session = $this->lineSession();

        $this->withSession($session)->get(route('marquee-texts.index'))->assertRedirect();
        $this->actingAs($this->makeUser('user'))->withSession($session)->get(route('marquee-texts.index'))->assertForbidden();
        $this->actingAs($this->makeUser('leader'))->withSession($session)->get(route('marquee-texts.index'))->assertOk();
        $this->actingAs($this->makeUser('admin'))->withSession($session)->get(route('marquee-texts.index'))->assertOk();
    }

    public function test_old_public_marquee_endpoint_is_gone(): void
    {
        $this->post('/marqueeText/update', ['text' => 'hacked'])->assertNotFound();
    }

    public function test_marquee_is_saved_per_line_and_logged(): void
    {
        $session = $this->lineSession();
        $lineId  = $session['selected_line_id'];
        $leader  = $this->makeUser('leader');

        // 1. Simpan → 1 baris untuk line ini
        $this->actingAs($leader)->withSession($session)
            ->put(route('marquee-texts.update'), ['text' => 'Zero accident'])
            ->assertRedirect(route('marquee-texts.index'));

        $this->assertSame('Zero accident', MarqueeText::query()->where('line_id', $lineId)->value('text'));
        $this->assertSame(1, MarqueeText::query()->where('line_id', $lineId)->count());

        // 2. Update → tercatat [lama, baru]
        $this->actingAs($leader)->withSession($session)
            ->put(route('marquee-texts.update'), ['text' => 'Safety first']);

        $log = ActivityLog::query()->where('subject_type', MarqueeText::class)->latest('id')->first();
        $this->assertSame('updated', $log->action);
        $this->assertSame(['Zero accident', 'Safety first'], $log->changes['text']);
        $this->assertSame($leader->id, $log->user_id);
        $this->assertSame($lineId, $log->line_id);

        // 3. Kosong → dihapus & tercatat deleted
        $this->actingAs($leader)->withSession($session)
            ->put(route('marquee-texts.update'), ['text' => '  ']);

        $this->assertNull(MarqueeText::query()->where('line_id', $lineId)->first());
        $this->assertSame('deleted', ActivityLog::query()->latest('id')->value('action'));
    }

    /* =====================================================================
     |  ACTIVITY LOG
     * ===================================================================== */

    public function test_activity_log_page_is_admin_only(): void
    {
        $this->actingAs($this->makeUser('leader'))->get(route('activity-logs.index'))->assertForbidden();

        $this->actingAs($this->makeUser('admin'))
            ->get(route('activity-logs.index', ['action' => 'login', 'search' => 'x']))
            ->assertOk()
            ->assertSee('User Activity');
    }

    public function test_login_failed_login_and_logout_are_logged(): void
    {
        $user = $this->makeUser('user', 'secret123');

        // 1. Password salah
        $this->postJson(route('login'), ['npk' => $user->npk, 'password' => 'wrong'])->assertStatus(401);
        $failed = ActivityLog::query()->latest('id')->first();
        $this->assertSame('login_failed', $failed->action);
        $this->assertSame($user->npk, $failed->user_npk);

        // 2. NPK tidak terdaftar
        $this->postJson(route('login'), ['npk' => 'no-such-npk', 'password' => 'x'])->assertStatus(401);
        $this->assertSame('no-such-npk', ActivityLog::query()->latest('id')->value('user_npk'));

        // 3. Login & logout
        $this->postJson(route('login'), ['npk' => $user->npk, 'password' => 'secret123'])->assertOk();
        $this->assertSame('login', ActivityLog::query()->latest('id')->value('action'));

        $this->post(route('logout'));
        $this->assertSame('logout', ActivityLog::query()->latest('id')->value('action'));
    }

    public function test_password_change_is_logged_without_value(): void
    {
        $admin  = $this->makeUser('admin');
        $target = $this->makeUser('user');

        $this->actingAs($admin)->put(route('users.update', $target), [
            'name'     => 'Renamed',
            'npk'      => $target->npk,
            'role'     => 'user',
            'password' => 'newpassword',
        ])->assertRedirect();

        $log = ActivityLog::query()->where('subject_type', User::class)->where('subject_id', $target->id)->latest('id')->first();

        $this->assertSame('updated', $log->action);
        $this->assertSame(['User Test', 'Renamed'], $log->changes['name']);
        $this->assertSame(['••••••', 'changed'], $log->changes['password']);
        $this->assertStringNotContainsString('$2y$', json_encode($log->changes));
    }

    public function test_actions_without_login_are_not_logged(): void
    {
        $before = ActivityLog::query()->count();

        MarqueeText::query()->updateOrCreate(['line_id' => Line::query()->value('id')], ['text' => 'from scheduler']);

        $this->assertSame($before, ActivityLog::query()->count());
    }
}
