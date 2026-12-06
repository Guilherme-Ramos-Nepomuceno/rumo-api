<?php

namespace Tests\Feature;

use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Tempo de cada etapa: ao ser feita, a etapa guarda o que o cronômetro da
 * tarefa correu desde a etapa anterior. Antes ela ficava com 0 e a tela
 * mostrava a estimativa no lugar do tempo gasto.
 */
class StepElapsedTimeTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00:00', 'UTC'));
        $this->eu = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Tarefa em andamento há 20 min (5 acumulados + 15 da sessão) com três etapas. */
    private function tarefaEmAndamento(): Task
    {
        $task = Task::factory()->create([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'status' => 'in-progress',
            'tracks_time' => true,
            'estimated_time' => 3600,
            'elapsed_time' => 300,
            'active_started_at' => now()->subMinutes(15),
            'current_subtask_index' => 0,
        ]);
        foreach (['Separar', 'Montar', 'Revisar'] as $order => $title) {
            Subtask::factory()->for($task)->create([
                'title' => $title,
                'estimated_time' => 1800,
                'elapsed_time' => 0,
                'completed' => false,
                'completed_at' => null,
                'order' => $order,
            ]);
        }

        return $task->fresh(['subtasks']);
    }

    private function etapas(Task $task)
    {
        return $task->subtasks()->orderBy('order')->get();
    }

    public function test_proxima_etapa_grava_o_tempo_gasto_e_nao_a_estimativa(): void
    {
        $task = $this->tarefaEmAndamento();
        [$primeira] = $this->etapas($task);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/subtasks/{$primeira->id}/tick")
            ->assertOk()
            ->assertJsonPath('data.subtasks.0.elapsed_time', 1200);

        // Mais 10 min: a segunda etapa fica com os 10, não com os 30 de tudo
        Carbon::setTestNow(now()->addMinutes(10));
        $segunda = $this->etapas($task)[1];
        $this->actingAsJwt($this->eu)->patchJson("/api/v1/subtasks/{$segunda->id}/tick")->assertOk();

        $this->assertSame(600, $segunda->fresh()->elapsed_time);
        // O cronômetro da tarefa continua com o acumulado de antes
        $this->assertSame(300, $task->fresh()->elapsed_time);
    }

    public function test_concluir_pelo_put_da_o_resto_do_tempo_a_ultima_etapa(): void
    {
        $task = $this->tarefaEmAndamento();
        [$a, $b, $c] = $this->etapas($task);
        $a->update(['completed' => true, 'completed_at' => now(), 'elapsed_time' => 400]);
        $b->update(['completed' => true, 'completed_at' => now(), 'elapsed_time' => 500]);

        // Como o front conclui: a tarefa inteira, com o tempo final e as etapas marcadas
        $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$task->id}", [
            'status' => 'completed',
            'elapsed_time' => 1500,
            'active_started_at' => null,
            'subtasks' => collect([$a, $b, $c])->map(fn ($s) => [
                'id' => $s->id,
                'title' => $s->title,
                'estimated_time' => 1800,
                'completed' => true,
            ])->all(),
        ])->assertOk();

        $this->assertSame(400, $a->fresh()->elapsed_time);
        $this->assertSame(500, $b->fresh()->elapsed_time);
        $this->assertSame(600, $c->fresh()->elapsed_time);
    }

    public function test_concluir_pelo_complete_da_o_resto_a_primeira_etapa_aberta(): void
    {
        $task = $this->tarefaEmAndamento();
        $task->update(['status' => 'paused', 'active_started_at' => null, 'elapsed_time' => 1000]);
        [$a, $b, $c] = $this->etapas($task);
        $a->update(['completed' => true, 'completed_at' => now(), 'elapsed_time' => 250]);

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/tasks/{$task->id}/complete", ['skipped_subtasks' => [$c->id]])
            ->assertOk();

        $this->assertSame(250, $a->fresh()->elapsed_time);
        $this->assertSame(750, $b->fresh()->elapsed_time);
        // A etapa não feita não ganha tempo
        $this->assertSame(0, $c->fresh()->elapsed_time);
        $this->assertTrue((bool) $c->fresh()->skipped);
    }

    public function test_adicionar_etapa_nao_zera_o_cronometro_da_tarefa(): void
    {
        $task = $this->tarefaEmAndamento();
        $etapas = $this->etapas($task)->map(fn ($s) => [
            'id' => $s->id,
            'title' => $s->title,
            'estimated_time' => 1800,
            'completed' => false,
        ])->all();
        $etapas[] = ['title' => 'Nova', 'estimated_time' => 600];

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$task->id}", ['subtasks' => $etapas])
            ->assertOk();

        $this->assertSame(300, $task->fresh()->elapsed_time);
    }
}
