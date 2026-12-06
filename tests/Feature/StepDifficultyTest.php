<?php

namespace Tests\Feature;

use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dificuldade da etapa (ADR-019): opcional, vai na lista de etapas do
 * PUT /tasks/{id}, na mesma escala da tarefa, e não passa para a próxima
 * ocorrência de uma tarefa periódica. A satisfação saiu: a que vier é ignorada.
 */
class StepDifficultyTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    private Task $tarefa;

    private Subtask $etapa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
        $this->tarefa = Task::factory()->create([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'status' => 'in-progress',
            'start_date' => now(),
            'completed_at' => null,
        ]);
        $this->etapa = $this->tarefa->subtasks()->create(['title' => 'Revisar', 'estimated_time' => 600, 'order' => 0]);
    }

    /** @param array<string, mixed> $body */
    private function salvar(array $body)
    {
        return $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$this->tarefa->id}", $body);
    }

    public function test_grava_e_devolve_a_dificuldade_da_etapa(): void
    {
        $this->salvar([
            'status' => 'completed',
            'subtasks' => [['id' => $this->etapa->id, 'title' => 'Revisar', 'estimated_time' => 600, 'completed' => true, 'difficulty' => 'very-hard']],
        ])
            ->assertOk()
            ->assertJsonPath('data.subtasks.0.difficulty', 'very-hard');

        $this->assertSame('very-hard', $this->etapa->fresh()->difficulty);
    }

    public function test_sem_a_chave_a_dificuldade_ja_gravada_fica(): void
    {
        $this->etapa->update(['difficulty' => 'easy']);

        // O formulário de edição manda as etapas sem a nota: ela não pode sumir
        $this->salvar(['subtasks' => [['id' => $this->etapa->id, 'title' => 'Revisar de novo', 'estimated_time' => 600]]])->assertOk();

        $this->assertSame('easy', $this->etapa->fresh()->difficulty);
        $this->assertSame('Revisar de novo', $this->etapa->fresh()->title);
    }

    public function test_dificuldade_fora_da_escala_e_recusada(): void
    {
        $this->salvar(['subtasks' => [['id' => $this->etapa->id, 'title' => 'Revisar', 'estimated_time' => 600, 'difficulty' => 'brutal']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subtasks.0.difficulty']);
    }

    public function test_proxima_ocorrencia_nao_herda_a_dificuldade_da_etapa(): void
    {
        $this->tarefa->update(['is_periodic' => true, 'periodic_value' => 1, 'periodic_unit' => 'days']);

        $this->salvar([
            'status' => 'completed',
            'subtasks' => [['id' => $this->etapa->id, 'title' => 'Revisar', 'estimated_time' => 600, 'completed' => true, 'difficulty' => 'hard']],
        ])->assertOk();

        $proxima = Task::where('user_id', $this->eu->id)->where('status', 'pending')->with('subtasks')->sole();
        $this->assertSame('Revisar', $proxima->subtasks->first()->title);
        $this->assertNull($proxima->subtasks->first()->difficulty);
    }

    public function test_satisfacao_da_tarefa_e_ignorada_e_nao_volta(): void
    {
        $this->salvar(['status' => 'completed', 'actual_difficulty' => 'hard', 'actual_satisfaction' => 5, 'rating_source' => 'asked'])
            ->assertOk()
            ->assertJsonPath('data.actual_difficulty', 'hard')
            ->assertJsonMissingPath('data.actual_satisfaction');

        $this->assertNull($this->tarefa->fresh()->actual_satisfaction);
    }

    public function test_satisfacao_gravada_antes_fica_no_banco_sem_aparecer(): void
    {
        $antiga = Task::factory()->completed()->create(['user_id' => $this->eu->id, 'category_id' => null, 'actual_satisfaction' => 4]);

        $this->actingAsJwt($this->eu)->getJson('/api/v1/tasks/history')
            ->assertOk()
            ->assertJsonMissingPath('data.0.actual_satisfaction')
            ->assertJsonMissingPath('stats.avg_satisfaction');

        $this->assertSame(4, (int) $antiga->fresh()->actual_satisfaction);
    }
}
