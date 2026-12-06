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

    /** PRD-004, fase 1: sem notas esperadas, a série antiga não passa a dela para a próxima ocorrência. */
    public function test_proxima_ocorrencia_nao_herda_nota_esperada_nem_avaliacao(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'days')->create(["expected_satisfaction" => 4, "expected_difficulty" => "hard"]);

        $this->actingAsJwt($user)
            ->postJson("/api/v1/tasks/{$task->id}/complete", ["actual_difficulty" => "easy", "actual_satisfaction" => 2])
            ->assertOk()
            ->assertJsonMissingPath("data.expected_satisfaction")
            ->assertJsonMissingPath("data.expected_difficulty");

        $next = $user->tasks()->where("status", "pending")->sole();
        $this->assertNull($next->expected_satisfaction);
        $this->assertNull($next->expected_difficulty);
        $this->assertNull($next->actual_satisfaction);
    }

    /** PRD-004, fase 1: a API ignora nota esperada enviada por um front antigo. */
    public function test_tarefa_criada_ignora_nota_esperada(): void
    {
        $user = User::factory()->create();

        $id = $this->actingAsJwt($user)
            ->postJson("/api/v1/tasks", ["title" => "Ligar para o banco", "start_date" => now()->toDateString(), "end_date" => now()->toDateString(), "expected_satisfaction" => 4, "expected_difficulty" => "hard"])
            ->assertCreated()
            ->json("data.id");

        $task = Task::findOrFail($id);
        $this->assertNull($task->expected_satisfaction);
        $this->assertNull($task->expected_difficulty);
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

    /** Tarefa semanal em segunda e domingo: a API recebe, devolve e recusa dia fora de 0 a 6. */
    public function test_tarefa_semanal_guarda_os_dias_escolhidos(): void
    {
        $user = User::factory()->create();
        $base = ["title" => "Revisão", "start_date" => "2026-11-30T03:00:00Z", "end_date" => "2026-11-30T03:00:00Z", "is_periodic" => true, "periodic_value" => 1, "periodic_unit" => "weeks"];

        $id = $this->actingAsJwt($user)
            ->postJson("/api/v1/tasks", $base + ["periodic_weekdays" => [1, 0]])
            ->assertCreated()
            ->assertJsonPath("data.periodic_weekdays", [0, 1])
            ->json("data.id");

        $this->actingAsJwt($user)
            ->withHeader("X-Timezone", "America/Sao_Paulo")
            ->postJson("/api/v1/tasks/{$id}/complete", [])
            ->assertOk();
        $next = $user->tasks()->where("status", "pending")->sole();
        $this->assertSame("2026-12-06", $next->end_date->setTimezone("America/Sao_Paulo")->toDateString());

        $this->actingAsJwt($user)->postJson("/api/v1/tasks", $base + ["periodic_weekdays" => [7]])->assertUnprocessable();
    }
}
