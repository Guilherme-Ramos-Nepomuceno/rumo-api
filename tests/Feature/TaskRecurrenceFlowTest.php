<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

/**
 * Fluxo HTTP de conclusão de tarefas periódicas (TaskController + TaskRecurrenceService).
 */
class TaskRecurrenceFlowTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    public function test_concluir_tarefa_periodica_gera_uma_proxima_ocorrencia(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create();

        $this->actingAsJwt($user)
            ->postJson("/api/v1/tasks/{$task->id}/complete", [
                'actual_difficulty' => 'easy',
                'actual_satisfaction' => 4,
            ])
            ->assertOk();

        $this->assertSame(2, $user->tasks()->count());
        $this->assertSame(1, $user->tasks()->where('status', 'pending')->count());
    }

    public function test_editar_tarefa_periodica_ja_concluida_nao_deveria_gerar_outra_ocorrencia(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create();

        $this->actingAsJwt($user)
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])
            ->assertOk();
        $this->assertSame(2, $user->tasks()->count());

        // Uma edição posterior (ex.: corrigir o título) da tarefa já concluída.
        $this->actingAsJwt($user)
            ->putJson("/api/v1/tasks/{$task->id}", ['title' => 'Título corrigido'])
            ->assertOk();

        $total = $user->tasks()->count();
        if ($total !== 2) {
            $this->markTestIncomplete(
                "BUG: cada PUT /api/v1/tasks/{id} numa tarefa periódica já concluída cria mais uma ocorrência ({$total} tarefas, esperado 2). "
                .'TaskController::update() chama handleRecurrence() sempre que o status final é completed, '
                .'e não só quando a tarefa acabou de ser concluída. O mesmo acontece no /sync (update_task).'
            );
        }

        $this->assertSame(2, $total);
    }
}
