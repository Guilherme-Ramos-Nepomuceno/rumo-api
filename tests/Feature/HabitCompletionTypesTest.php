<?php

namespace Tests\Feature;

use App\Models\Habit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HabitCompletionTypesTest extends TestCase
{
    use RefreshDatabase;

    public function test_habit_stores_weekly_target_and_checkin_stores_elapsed_seconds(): void
    {
        $user = User::factory()->create();

        $created = $this->actingAsJwt($user)->postJson('/api/v1/habits', [
            'title'         => 'Meditar',
            'stage'         => 'acting',
            'tracks_time'   => true,
            'weekly_target' => 2,
            'std_version'   => '10 min',
        ]);

        $created->assertStatus(201)->assertJsonPath('weekly_target', 2);

        $habitId = $created->json('id');

        $checkin = $this->actingAsJwt($user)->postJson("/api/v1/habits/{$habitId}/checkins", [
            'date'            => '2026-11-29',
            'version'         => 'std',
            'elapsed_seconds' => 600,
        ]);

        $checkin->assertStatus(201)
            ->assertJsonPath('elapsed_seconds', 600)
            ->assertJsonPath('version', 'std');

        $this->assertDatabaseHas('habits', ['id' => $habitId, 'weekly_target' => 2]);
        $this->assertDatabaseHas('habit_checkins', ['habit_id' => $habitId, 'elapsed_seconds' => 600]);
    }
}
