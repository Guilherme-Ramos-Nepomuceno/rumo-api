<?php

namespace Tests\Unit\Services;

use App\Models\Subtask;
use App\Models\Task;
use App\Services\TaskProgressService;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

class TaskProgressServiceTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    private TaskProgressService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TaskProgressService();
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

    public function test_tempo_decorrido_da_tarefa_e_a_soma_das_subtasks(): void
    {
        $task = $this->taskWithSubtasks([[true, 120], [false, 30], [false, 0]], ['elapsed_time' => 9999]);

        $result = $this->service->updateTaskProgress($task);

        // O valor anterior da tarefa é substituído pela soma das subtasks.
        $this->assertSame(150, $result->elapsed_time);
    }

    public function test_resultado_e_persistido_no_banco(): void
    {
        $task = $this->taskWithSubtasks([[true, 60], [false, 40]]);

        $this->service->updateTaskProgress($task);

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'progress' => 50, 'elapsed_time' => 100]);
    }

    // ---------------------------------------------------------------------
    // tickSubtask
    // ---------------------------------------------------------------------

    public function test_tick_marca_subtask_como_concluida_com_data_e_tempo(): void
    {
        Carbon::setTestNow('2026-03-10 14:30:00');
        $task = $this->taskWithSubtasks([[false, 100], [false, 0]]);
        $subtask = $task->subtasks->first();

        $this->service->tickSubtask($subtask, 50);

        $subtask->refresh();
        $this->assertTrue($subtask->completed);
        $this->assertTrue($subtask->completed_at->equalTo(Carbon::parse('2026-03-10 14:30:00')));
        $this->assertSame(150, $subtask->elapsed_time);
    }

    public function test_tick_sem_incremento_nao_altera_tempo_da_subtask(): void
    {
        $task = $this->taskWithSubtasks([[false, 100]]);
        $subtask = $task->subtasks->first();

        $this->service->tickSubtask($subtask);

        $this->assertSame(100, $subtask->fresh()->elapsed_time);
    }

    public function test_tick_recalcula_progresso_indice_e_tempo_da_tarefa(): void
    {
        $task = $this->taskWithSubtasks([[true, 60], [false, 0], [false, 0], [false, 0]]);
        $segunda = $task->subtasks[1];

        $result = $this->service->tickSubtask($segunda, 40);

        $this->assertInstanceOf(Task::class, $result);
        $this->assertSame($task->id, $result->id);
        $this->assertSame(50, $result->progress);
        $this->assertSame(2, (int) $result->current_subtask_index);
        $this->assertSame(100, $result->elapsed_time);
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'progress' => 50,
            'current_subtask_index' => 2,
            'elapsed_time' => 100,
        ]);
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

    public function test_tick_em_subtask_ja_concluida_nao_altera_contagem(): void
    {
        $task = $this->taskWithSubtasks([[true, 10], [false, 0]]);

        $result = $this->service->tickSubtask($task->subtasks[0], 5);

        $this->assertSame(50, $result->progress);
        $this->assertSame(1, (int) $result->current_subtask_index);
        // O incremento de tempo continua sendo somado.
        $this->assertSame(15, $task->subtasks[0]->fresh()->elapsed_time);
    }
}
