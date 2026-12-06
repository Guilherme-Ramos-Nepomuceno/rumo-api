<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\HabitCheckin;
use App\Models\Objective;
use App\Models\ShareLink;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class Phase7ApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_share_links_index_lists_active_user_links_with_titles(): void
    {
        $user = User::factory()->create();
        $task = $user->tasks()->create(['title' => 'Estudar Cálculo', 'status' => 'completed', 'completed_at' => now()]);

        ShareLink::create([
            'user_id' => $user->id,
            'token' => ShareLink::newToken(),
            'kind' => 'task',
            'target_id' => $task->id,
            'includes' => [],
            'timezone' => 'America/Sao_Paulo',
        ]);

        $res = $this->actingAsJwt($user)->getJson('/api/v1/share-links');
        $res->assertStatus(200)
            ->assertJsonCount(1, 'links')
            ->assertJsonPath('links.0.title', 'Estudar Cálculo');
    }

    public function test_categories_support_archive_toggle_tasks_count_and_merge(): void
    {
        $user = User::factory()->create();
        $faculdade = $user->categories()->create(['label' => 'Faculdade', 'quadrant' => 'mental']);
        $estudo = $user->categories()->create(['label' => 'Estudo', 'quadrant' => 'mental']);
        $user->tasks()->create(['title' => 'Lista 1', 'category_id' => $faculdade->id, 'status' => 'pending']);

        // Arquivar e desarquivar
        $archived = $this->actingAsJwt($user)->patchJson("/api/v1/categories/{$faculdade->id}", ['archived' => true]);
        $archived->assertStatus(200)
            ->assertJsonPath('data.archived', true)
            ->assertJsonPath('data.tasks_count', 1);

        // Mesclar Faculdade -> Estudo
        $merged = $this->actingAsJwt($user)->postJson("/api/v1/categories/{$faculdade->id}/merge", ['target_id' => $estudo->id]);
        $merged->assertStatus(200)
            ->assertJsonPath('data.id', $estudo->id)
            ->assertJsonPath('data.tasks_count', 1);

        $this->assertDatabaseMissing('categories', ['id' => $faculdade->id]);
        $this->assertDatabaseHas('tasks', ['title' => 'Lista 1', 'category_id' => $estudo->id]);
    }

    public function test_weekly_review_includes_habits_completed_and_top_objective(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:00:00', 'UTC'));
        $user = User::factory()->create();

        $habit = $user->habits()->create(['title' => 'Meditar', 'stage' => 'acting']);
        HabitCheckin::create(['habit_id' => $habit->id, 'date' => '2026-11-24', 'version' => 'std']);
        HabitCheckin::create(['habit_id' => $habit->id, 'date' => '2026-11-25', 'version' => 'min']);

        $obj = Objective::create(['user_id' => $user->id, 'title' => 'Aprender Go', 'status' => 'active']);
        $task = $user->tasks()->create([
            'title' => 'Capítulo 1',
            'status' => 'completed',
            'completed_at' => Carbon::parse('2026-11-24 15:00:00', 'UTC'),
            'elapsed_time' => 1800,
        ]);
        $obj->tasks()->attach($task->id);

        $res = $this->actingAsJwt($user)->getJson('/api/v1/stats/review?week=2026-W48');
        $res->assertStatus(200)
            ->assertJsonPath('summary.habits_completed', 2)
            ->assertJsonPath('summary.top_objective.title', 'Aprender Go')
            ->assertJsonPath('summary.top_objective.completed_count', 1);

        Carbon::setTestNow();
    }
}
