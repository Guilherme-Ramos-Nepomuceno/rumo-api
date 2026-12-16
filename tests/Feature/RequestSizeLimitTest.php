<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tamanho do que a pessoa manda. Sem limite, um corpo de 1 MB levava milhares
 * de etapas ou de itens no reordenar (uma consulta para cada) e parava a API
 * para todo mundo, e o título de etapa acima de 255 caía num 500 do banco.
 */
class RequestSizeLimitTest extends TestCase
{
    use RefreshDatabase;

    private function steps(int $count, int $titleLength = 10): array
    {
        return array_map(fn (int $i) => ['title' => str_repeat('a', $titleLength), 'estimated_time' => 60], range(1, $count));
    }

    private function newTask(array $extra): array
    {
        return ['title' => 'Mudança', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15', ...$extra];
    }

    public function test_tarefa_tem_ate_100_etapas_com_nome_de_ate_255(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->postJson('/api/v1/tasks', $this->newTask(['subtasks' => $this->steps(Task::MAX_STEPS + 1)]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.subtasks.0', 'Uma tarefa tem até 100 etapas.');
        $this->actingAsJwt($user)->postJson('/api/v1/tasks', $this->newTask(['subtasks' => $this->steps(1, 256)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subtasks.0.title' => 'O nome da etapa passa de 255 caracteres.']);
        $this->assertSame(0, Subtask::count());

        $this->actingAsJwt($user)->postJson('/api/v1/tasks', $this->newTask(['subtasks' => $this->steps(Task::MAX_STEPS, 255)]))
            ->assertCreated();

        $task = Task::where('user_id', $user->id)->sole();
        $this->actingAsJwt($user)->putJson("/api/v1/tasks/{$task->id}", ['subtasks' => $this->steps(Task::MAX_STEPS + 1)])
            ->assertUnprocessable();
        $this->assertSame(Task::MAX_STEPS, $task->subtasks()->count());
    }

    public function test_descricao_da_tarefa_e_do_projeto_tem_limite(): void
    {
        $user = User::factory()->create();
        $longa = str_repeat('a', Task::MAX_DESCRIPTION + 1);

        $this->actingAsJwt($user)->postJson('/api/v1/tasks', $this->newTask(['description' => $longa]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.description.0', 'A descrição passa de 20.000 caracteres.');
        $this->actingAsJwt($user)->postJson('/api/v1/projects', ['title' => 'Casa', 'description' => $longa])
            ->assertUnprocessable();

        $project = Project::factory()->for($user)->create();
        $this->actingAsJwt($user)->putJson("/api/v1/projects/{$project->id}", ['description' => $longa])
            ->assertUnprocessable();
    }

    public function test_reordenar_tem_ate_500_itens(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);
        $items = array_fill(0, Task::MAX_REORDER + 1, ['id' => $task->id, 'order' => 1, 'status' => 'pending']);

        DB::enableQueryLog();
        $this->actingAsJwt($user)->patchJson('/api/v1/tasks/reorder', ['items' => $items])
            ->assertUnprocessable()
            ->assertJsonPath('errors.items.0', 'Reordene até 500 tarefas por vez.');
        // Recusado antes de conferir cada item no banco
        $this->assertLessThan(20, count(DB::getQueryLog()));
    }
}
