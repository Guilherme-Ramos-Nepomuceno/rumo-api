<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fluxo HTTP de conclusão de tarefas periódicas (TaskController + TaskRecurrenceService).
 */
class TaskRecurrenceFlowTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_complete_repetido_e_idempotente(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create();
        $avaliacao = ['actual_difficulty' => 'easy', 'actual_satisfaction' => 4];

        $this->travelTo('2026-03-10 08:00:00');
        $this->actingAsJwt($user)->postJson("/api/v1/tasks/{$task->id}/complete", $avaliacao)->assertOk();
        $concluidaEm = $task->fresh()->completed_at;

        // Nova chamada mais tarde (ex.: duplo clique ou retry).
        $this->travelTo('2026-03-10 09:30:00');
        $this->actingAsJwt($user)
            ->postJson("/api/v1/tasks/{$task->id}/complete", ['actual_difficulty' => 'hard', 'actual_satisfaction' => 1])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $task->refresh();
        $this->assertSame(2, $user->tasks()->count());
        $this->assertTrue($task->completed_at->equalTo($concluidaEm));
        $this->assertSame('2026-03-10 08:00:00', $task->completed_at->format('Y-m-d H:i:s'));
        $this->assertSame('easy', $task->actual_difficulty);
    }

    public function test_sync_complete_task_com_retry_e_idempotente(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create();
        $acao = ['action' => 'complete_task', 'payload' => [
            'id' => $task->id, 'actual_difficulty' => 'easy', 'actual_satisfaction' => 4,
        ]];

        $this->travelTo('2026-03-10 08:00:00');
        $this->actingAsJwt($user)->postJson('/api/v1/sync', [$acao])->assertOk();

        // Retry da fila offline: a mesma ação reenviada, duas vezes, mais tarde.
        $this->travelTo('2026-03-10 09:30:00');
        $this->actingAsJwt($user)->postJson('/api/v1/sync', [$acao, $acao])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'success')
            ->assertJsonPath('results.1.status', 'success');

        $this->assertSame(2, $user->tasks()->count());
        $this->assertSame('2026-03-10 08:00:00', $task->fresh()->completed_at->format('Y-m-d H:i:s'));
    }
}
