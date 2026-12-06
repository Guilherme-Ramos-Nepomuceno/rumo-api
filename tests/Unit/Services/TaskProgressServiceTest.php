<?php

namespace Tests\Unit\Services;

use App\Models\Subtask;
use App\Models\Task;
use App\Services\TaskProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TaskProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    private TaskProgressService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TaskProgressService;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Cria uma tarefa com subtasks; $subtasks é uma lista de
     * [completed, elapsed_time] na ordem desejada.
     */
    private function taskWithSubtasks(array $subtasks, array $taskAttributes = []): Task
    {
        $task = Task::factory()->create($taskAttributes);

        foreach ($subtasks as $order => [$completed, $elapsed]) {
            Subtask::factory()->for($task)->create([
                'completed' => $completed,
                'completed_at' => $completed ? now() : null,
                'elapsed_time' => $elapsed,
                'order' => $order,
            ]);
        }

        return $task->fresh();
    }

    // ---------------------------------------------------------------------
    // updateTaskProgress
    // ---------------------------------------------------------------------

    public function test_tarefa_sem_subtasks_e_devolvida_sem_alteracoes(): void
    {
        $task = Task::factory()->create(['progress' => 40, 'elapsed_time' => 500]);

        $result = $this->service->updateTaskProgress($task);

        $this->assertSame($task, $result);
        $this->assertSame(40, $result->progress);
        $this->assertSame(500, $result->elapsed_time);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'progress' => 40, 'elapsed_time' => 500]);
    }

    public function test_nenhuma_subtask_concluida_resulta_em_progresso_zero(): void
    {
        $task = $this->taskWithSubtasks([[false, 0], [false, 0]], ['progress' => 50]);

        $result = $this->service->updateTaskProgress($task);

        $this->assertSame(0, $result->progress);
    }

    public function test_todas_as_subtasks_concluidas_resulta_em_cem_por_cento(): void
    {
        $task = $this->taskWithSubtasks([[true, 0], [true, 0], [true, 0]]);

        $result = $this->service->updateTaskProgress($task);

        $this->assertSame(100, $result->progress);
    }

    public function test_progresso_parcial_e_truncado_para_baixo(): void
    {
        $umTerco = $this->taskWithSubtasks([[true, 0], [false, 0], [false, 0]]);
        $doisTercos = $this->taskWithSubtasks([[true, 0], [true, 0], [false, 0]]);

        $this->assertSame(33, $this->service->updateTaskProgress($umTerco)->progress);
        $this->assertSame(66, $this->service->updateTaskProgress($doisTercos)->progress);
    }

    public function test_salvar_etapas_nao_mexe_no_tempo_da_tarefa(): void
    {
        // Regressão: o tempo da tarefa era trocado pela soma das etapas (quase
        // sempre zero), e salvar a lista de etapas zerava o cronômetro.
        $task = $this->taskWithSubtasks([[true, 120], [false, 0]], ['elapsed_time' => 900]);

        $result = $this->service->updateTaskProgress($task);

        $this->assertSame(900, $result->elapsed_time);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'progress' => 50, 'elapsed_time' => 900]);
    }

    // ---------------------------------------------------------------------
    // tickSubtask
    // ---------------------------------------------------------------------

    public function test_tick_grava_na_etapa_o_tempo_corrido_desde_a_anterior(): void
    {
        Carbon::setTestNow('2026-03-10 14:30:00');
        // 10 min acumulados + 5 min da sessão atual; a primeira etapa gastou 4 min
        $task = $this->taskWithSubtasks([[true, 240], [false, 0], [false, 0]], [
            'status' => 'in-progress',
            'tracks_time' => true,
            'elapsed_time' => 600,
            'active_started_at' => now()->subMinutes(5),
        ]);
        $segunda = $task->subtasks[1];

        $result = $this->service->tickSubtask($segunda);

        $segunda->refresh();
        $this->assertTrue($segunda->completed);
        $this->assertTrue($segunda->completed_at->equalTo(Carbon::parse('2026-03-10 14:30:00')));
        $this->assertSame(900 - 240, $segunda->elapsed_time);
        // O cronômetro da tarefa não muda
        $this->assertSame(600, $result->fresh()->elapsed_time);
    }

    public function test_tick_com_tarefa_pausada_usa_so_o_acumulado(): void
    {
        $task = $this->taskWithSubtasks([[false, 0]], [
            'status' => 'paused',
            'tracks_time' => true,
            'elapsed_time' => 300,
            'active_started_at' => null,
        ]);

        $this->service->tickSubtask($task->subtasks[0]);

        $this->assertSame(300, $task->subtasks[0]->fresh()->elapsed_time);
    }

    public function test_tick_em_tarefa_sem_tempo_nao_grava_tempo(): void
    {
        $task = $this->taskWithSubtasks([[false, 0]], ['tracks_time' => false, 'elapsed_time' => 300]);

        $this->service->tickSubtask($task->subtasks[0]);

        $this->assertSame(0, $task->subtasks[0]->fresh()->elapsed_time);
    }

    public function test_tick_nunca_grava_tempo_negativo(): void
    {
        $task = $this->taskWithSubtasks([[true, 500], [false, 0]], ['tracks_time' => true, 'elapsed_time' => 100]);

        $this->service->tickSubtask($task->subtasks[1]);

        $this->assertSame(0, $task->subtasks[1]->fresh()->elapsed_time);
    }

    public function test_tick_recalcula_progresso_e_indice(): void
    {
        $task = $this->taskWithSubtasks([[true, 60], [false, 0], [false, 0], [false, 0]]);

        $result = $this->service->tickSubtask($task->subtasks[1]);

        $this->assertSame($task->id, $result->id);
        $this->assertSame(50, $result->progress);
        $this->assertSame(2, (int) $result->current_subtask_index);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'progress' => 50, 'current_subtask_index' => 2]);
    }

    public function test_tick_da_ultima_subtask_leva_a_tarefa_a_cem_por_cento(): void
    {
        $task = $this->taskWithSubtasks([[true, 0], [false, 0]]);

        $result = $this->service->tickSubtask($task->subtasks[1]);

        $this->assertSame(100, $result->progress);
        $this->assertSame(2, (int) $result->current_subtask_index);
    }

    public function test_tick_fora_de_ordem_usa_a_quantidade_de_concluidas_como_indice(): void
    {
        // O índice é a contagem de subtasks concluídas, não a posição da subtask marcada.
        $task = $this->taskWithSubtasks([[false, 0], [false, 0], [false, 0]]);

        $result = $this->service->tickSubtask($task->subtasks[2]);

        $this->assertSame(1, (int) $result->current_subtask_index);
        $this->assertSame(33, $result->progress);
    }

    public function test_tick_em_etapa_ja_feita_nao_soma_tempo_de_novo(): void
    {
        $task = $this->taskWithSubtasks([[true, 10], [false, 0]], ['tracks_time' => true, 'elapsed_time' => 999]);

        $this->service->tickSubtask($task->subtasks[0]);

        $this->assertSame(10, $task->subtasks[0]->fresh()->elapsed_time);
    }
}
