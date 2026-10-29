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

    public function test_editar_tarefa_periodica_ja_concluida_nao_gera_outra_ocorrencia(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create();

        $this->actingAsJwt($user)
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])
            ->assertOk();
        $this->assertSame(2, $user->tasks()->count());

        // Edições posteriores da tarefa já concluída (com ou sem reenviar o status).
        $this->actingAsJwt($user)
            ->putJson("/api/v1/tasks/{$task->id}", ['title' => 'Título corrigido'])
            ->assertOk();
        $this->actingAsJwt($user)
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed', 'actual_satisfaction' => 5])
            ->assertOk();

        $this->assertSame(2, $user->tasks()->count());
    }

    public function test_sync_update_task_gera_ocorrencia_so_na_transicao_para_concluida(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create();

        $acao = fn (array $payload) => ['action' => 'update_task', 'payload' => ['id' => $task->id] + $payload];

        // A mesma ação reenviada (ex.: retry da fila offline) e uma edição posterior.
        $this->actingAsJwt($user)->postJson('/api/v1/sync', [
            $acao(['status' => 'completed']),
            $acao(['status' => 'completed']),
            $acao(['title' => 'Título corrigido']),
        ])->assertOk();

        $this->assertSame(2, $user->tasks()->count());
        $this->assertSame(1, $user->tasks()->where('status', 'pending')->count());
    }
}
