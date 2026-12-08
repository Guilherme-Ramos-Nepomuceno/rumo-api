<?php

namespace Tests\Feature;

use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Tempo de cada etapa (ADR-027): é a soma das sessões de trabalho nela. O
 * play na tarefa com etapas trabalha na etapa atual; o "próxima etapa" fecha
 * a sessão dela e abre a da seguinte. O navegador nunca manda o tempo.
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

    /** Tarefa pausada com três etapas abertas e nenhum tempo. */
    private function tarefaComEtapas(): Task
    {
        $task = Task::factory()->create([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'status' => 'pending',
            'tracks_time' => true,
            'estimated_time' => 3600,
            'elapsed_time' => 0,
            'active_started_at' => null,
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

    private function play(Task $task): void
    {
        $this->actingAsJwt($this->eu)->postJson("/api/v1/tasks/{$task->id}/play")->assertOk();
    }

    public function test_proxima_etapa_grava_o_tempo_gasto_e_segue_na_seguinte(): void
    {
        $task = $this->tarefaComEtapas();
        [$primeira, $segunda] = $this->etapas($task);
        $this->play($task);

        Carbon::setTestNow(now()->addMinutes(20));
        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/subtasks/{$primeira->id}/tick")
            ->assertOk()
            ->assertJsonPath('data.subtasks.0.elapsed_time', 1200)
            ->assertJsonPath('data.status', 'in-progress');

        // Mais 10 min: a segunda etapa fica com os 10, não com os 30 de tudo
        Carbon::setTestNow(now()->addMinutes(10));
        $this->actingAsJwt($this->eu)->patchJson("/api/v1/subtasks/{$segunda->id}/tick")->assertOk();

        $this->assertSame(600, $segunda->fresh()->elapsed_time);
        // O tempo da tarefa é a soma das sessões fechadas, e a terceira etapa já começou
        $this->assertSame(1800, $task->fresh()->elapsed_time);
        $this->assertTrue($task->fresh()->active_started_at->equalTo(now()));
        $this->assertSame(1, WorkSession::where('subtask_id', $this->etapas($task)[2]->id)->whereNull('ended_at')->count());
    }

    public function test_pausar_e_voltar_soma_na_mesma_etapa(): void
    {
        $task = $this->tarefaComEtapas();
        [$primeira] = $this->etapas($task);

        $this->play($task);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAsJwt($this->eu)->postJson("/api/v1/tasks/{$task->id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        Carbon::setTestNow(now()->addHour());
        $this->play($task);
        Carbon::setTestNow(now()->addMinutes(3));
        $this->actingAsJwt($this->eu)->patchJson("/api/v1/subtasks/{$primeira->id}/tick")->assertOk();

        $this->assertSame(480, $primeira->fresh()->elapsed_time);
    }

    public function test_concluir_pelo_put_fecha_a_sessao_da_etapa_e_ignora_o_tempo_do_navegador(): void
    {
        $task = $this->tarefaComEtapas();
        [$a, $b, $c] = $this->etapas($task);
        $this->play($task);
        Carbon::setTestNow(now()->addMinutes(4));
        $this->actingAsJwt($this->eu)->patchJson("/api/v1/subtasks/{$a->id}/tick")->assertOk();
        Carbon::setTestNow(now()->addMinutes(6));

        // Como o front conclui: a tarefa inteira, com as etapas marcadas
        $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$task->id}", [
            'status' => 'completed',
            'elapsed_time' => 99999,
            'active_started_at' => null,
            'subtasks' => collect([$a, $b, $c])->map(fn ($s) => [
                'id' => $s->id,
                'title' => $s->title,
                'estimated_time' => 1800,
                'completed' => true,
            ])->all(),
        ])->assertOk();

        $this->assertSame(240, $a->fresh()->elapsed_time);
        $this->assertSame(360, $b->fresh()->elapsed_time);
        // Fechada junto, sem sessão nela: não se inventa uma divisão
        $this->assertSame(0, $c->fresh()->elapsed_time);
        $this->assertSame(600, $task->fresh()->elapsed_time);
        $this->assertNull($task->fresh()->active_started_at);
        $this->assertSame(0, WorkSession::whereNull('ended_at')->count());
    }

    public function test_concluir_pelo_complete_fecha_a_sessao_aberta(): void
    {
        $task = $this->tarefaComEtapas();
        [, $b, $c] = $this->etapas($task);
        $this->play($task);
        Carbon::setTestNow(now()->addMinutes(12));

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/tasks/{$task->id}/complete", ['skipped_subtasks' => [$c->id]])
            ->assertOk();

        $this->assertSame(720, $this->etapas($task)[0]->elapsed_time);
        $this->assertSame(0, $b->fresh()->elapsed_time);
        // A etapa não feita não ganha tempo
        $this->assertSame(0, $c->fresh()->elapsed_time);
        $this->assertTrue((bool) $c->fresh()->skipped);
        $this->assertSame(720, $task->fresh()->elapsed_time);
    }

    public function test_adicionar_etapa_nao_zera_o_cronometro_da_tarefa(): void
    {
        $task = $this->tarefaComEtapas();
        $this->play($task);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAsJwt($this->eu)->postJson("/api/v1/tasks/{$task->id}/pause")->assertOk();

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

    public function test_tempo_de_antes_das_sessoes_continua_no_total(): void
    {
        // Registro de antes das sessões: 10 min na tarefa, 4 deles na primeira etapa
        $task = $this->tarefaComEtapas();
        $task->update(['status' => 'paused', 'elapsed_time' => 600]);
        $this->etapas($task)[0]->update(['completed' => true, 'completed_at' => now(), 'elapsed_time' => 240]);

        $this->play($task);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->actingAsJwt($this->eu)->postJson("/api/v1/tasks/{$task->id}/pause")->assertOk();

        $this->assertSame(720, $task->fresh()->elapsed_time);
        $this->assertSame(240, $this->etapas($task)[0]->elapsed_time);
        $this->assertSame(120, $this->etapas($task)[1]->elapsed_time);
    }
}
