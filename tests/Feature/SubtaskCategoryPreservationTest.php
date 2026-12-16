<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubtaskCategoryPreservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tick_subtask_returns_loaded_category_so_frontend_never_falls_back_to_outros(): void
    {
        $user = User::factory()->create();
        $category = Category::create([
            'user_id' => $user->id,
            'label' => 'Estudo',
            'color' => '#6366f1',
            'icon' => 'BookOpen',
            'quadrant' => 'mental',
            'is_system' => false,
        ]);

        $task = Task::factory()->create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'status' => 'in-progress',
            'start_date' => now(),
            'end_date' => now(),
            'estimated_time' => 3600,
        ]);

        $sub1 = $task->subtasks()->create(['title' => 'Etapa 1', 'estimated_time' => 1800, 'order' => 0]);
        $task->subtasks()->create(['title' => 'Etapa 2', 'estimated_time' => 1800, 'order' => 1]);

        $response = $this->actingAsJwt($user)
            ->patchJson("/api/v1/subtasks/{$sub1->id}/tick", ['elapsed_time_increment' => 0]);

        $response->assertOk()
            ->assertJsonPath('data.category_id', $category->id)
            ->assertJsonPath('data.category.id', $category->id)
            ->assertJsonPath('data.category.label', 'Estudo');
    }

    public function test_updating_task_with_empty_or_invalid_category_preserves_existing_category(): void
    {
        $user = User::factory()->create();
        $category = Category::create([
            'user_id' => $user->id,
            'label' => 'Trabalho',
            'color' => '#6366f1',
            'icon' => 'Briefcase',
            'quadrant' => 'mental',
            'is_system' => false,
        ]);

        $task = Task::factory()->create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'status' => 'in-progress',
            'start_date' => now(),
            'end_date' => now(),
        ]);

        $response = $this->actingAsJwt($user)
            ->putJson("/api/v1/tasks/{$task->id}", [
                'title' => 'Relatório atualizado',
                'category_id' => '',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.category.id', $category->id)
            ->assertJsonPath('data.category.label', 'Trabalho');

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'category_id' => $category->id,
        ]);
    }
}
