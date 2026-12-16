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
}
