<?php

namespace Tests\Feature;

use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Etapas não feitas ao concluir (PRD-001, fase 4). */
class SkippedSubtasksTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eu = User::factory()->create();
    }

    /** Treino com três exercícios, nenhum marcado ainda. */
    private function treino(array $overrides = []): Task
    {
        $task = Task::factory()->create(array_merge([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'title' => 'Treino A',
            'status' => 'in-progress',
            'start_date' => now(),
            'estimated_time' => 0,
            'completed_at' => null,
        ], $overrides));

        foreach (['Agachamento', 'Supino', 'Corrida'] as $i => $title) {
            Subtask::create(['task_id' => $task->id, 'title' => $title, 'estimated_time' => 300, 'order' => $i, 'sets' => 3, 'reps' => 12]);
        }

        return $task->fresh('subtasks');
    }

    private function payload(Task $task, array $skippedTitles): array
    {
        return [
            'status' => 'completed',
            'subtasks' => $task->subtasks->map(fn ($s) => [
                'id' => $s->id,
                'title' => $s->title,
                'estimated_time' => $s->estimated_time,
                'completed' => ! in_array($s->title, $skippedTitles, true),
                'skipped' => in_array($s->title, $skippedTitles, true),
            ])->all(),
        ];
    }

    public function test_concluir_pelo_put_deixa_a_etapa_nao_feita_como_nao_feita(): void
    {
        $task = $this->treino();

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$task->id}", $this->payload($task, ['Corrida']))
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.subtasks.0.completed', true)
            ->assertJsonPath('data.subtasks.2.completed', false)
            ->assertJsonPath('data.subtasks.2.skipped', true);

        $feitas = $task->subtasks()->where('completed', true)->get();
        $this->assertCount(2, $feitas);
        $this->assertTrue($feitas->every(fn ($s) => $s->completed_at !== null), 'feita sem data ganha a data da conclusão');
    }

    public function test_concluir_sem_dizer_nada_marca_todas_como_feitas(): void
    {
        $task = $this->treino();

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])
            ->assertOk();

        $this->assertSame(3, $task->subtasks()->where('completed', true)->count());
    }

    public function test_rota_de_concluir_aceita_as_etapas_nao_feitas(): void
    {
        $task = $this->treino();
        $corrida = $task->subtasks->firstWhere('title', 'Corrida');

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/tasks/{$task->id}/complete", ['skipped_subtasks' => [$corrida->id]])
            ->assertOk();

        $this->assertTrue($corrida->fresh()->skipped);
        $this->assertFalse($corrida->fresh()->completed);
        $this->assertSame(2, $task->subtasks()->where('completed', true)->count());
    }

    public function test_nao_mexe_em_etapa_de_outra_tarefa(): void
    {
        $task = $this->treino();
        $outra = $this->treino(['title' => 'Treino B']);
        $alheia = $outra->subtasks->first();

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/tasks/{$task->id}/complete", ['skipped_subtasks' => [$alheia->id]])
            ->assertOk();

        $this->assertFalse($alheia->fresh()->skipped);
    }

    public function test_proxima_ocorrencia_comeca_sem_etapa_nao_feita(): void
    {
        $task = $this->treino(['is_periodic' => true, 'periodic_value' => 1, 'periodic_unit' => 'days']);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$task->id}", $this->payload($task, ['Corrida']))
            ->assertOk();

        $proxima = Task::where('user_id', $this->eu->id)->where('status', 'pending')->where('title', 'Treino A')->firstOrFail();
        $this->assertSame(0, $proxima->subtasks()->where('skipped', true)->count());
        $this->assertSame(0, $proxima->subtasks()->where('completed', true)->count());
    }
}
