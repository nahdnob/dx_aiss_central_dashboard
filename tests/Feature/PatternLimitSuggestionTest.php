<?php

namespace Tests\Feature;

use App\Models\Pattern;
use App\Models\User;
use Tests\TestCase;

class PatternLimitSuggestionTest extends TestCase
{
    private function pattern(): Pattern
    {
        $pattern = Pattern::query()->orderBy('id')->first();

        if (!$pattern) {
            $this->markTestSkipped('Butuh minimal satu Pattern di database (jalankan seeder).');
        }

        return $pattern;
    }

    private function as(string $role, Pattern $pattern): static
    {
        return $this->actingAs(new User(['name' => ucfirst($role), 'npk' => "$role-1", 'role' => $role]))
            ->withSession(['selected_line_id' => $pattern->line_id]);
    }

    public function test_leader_gets_limit_suggestion_json(): void
    {
        $pattern = $this->pattern();

        $this->as('leader', $pattern)
            ->getJson(route('cycletimes.setting.suggest-limits', ['setting' => $pattern->id, 'days' => 30]))
            ->assertOk()
            ->assertJsonPath('pattern.id', $pattern->id)
            ->assertJsonPath('period.days', 30)
            ->assertJsonStructure(['pattern', 'period', 'min_points', 'positions', 'suggested']);
    }

    public function test_invalid_days_is_rejected(): void
    {
        $pattern = $this->pattern();

        $this->as('leader', $pattern)
            ->getJson(route('cycletimes.setting.suggest-limits', ['setting' => $pattern->id, 'days' => 5]))
            ->assertUnprocessable();
    }

    public function test_regular_user_cannot_request_suggestion(): void
    {
        $pattern = $this->pattern();

        $this->as('user', $pattern)
            ->get(route('cycletimes.setting.suggest-limits', $pattern->id))
            ->assertStatus(403);
    }
}
