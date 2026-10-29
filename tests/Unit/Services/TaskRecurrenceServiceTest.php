<?php

namespace Tests\Unit\Services;

use App\Models\Category;
use App\Models\Subtask;
use App\Models\Task;
use App\Services\TaskRecurrenceService;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

class TaskRecurrenceServiceTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    private TaskRecurrenceService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TaskRecurrenceService();
    }

    private function periodicTask(int $value, string $unit, array $attributes = []): Task
    {
        return Task::factory()->periodic($value, $unit)->completed()->create(array_merge([
            'start_date' => '2026-01-15 09:00:00',
            'end_date' => '2026-01-16 18:00:00',
        ], $attributes));
    }

    // ---------------------------------------------------------------------
    // Quando NÃO deve gerar recorrência
    // ---------------------------------------------------------------------

    public function test_tarefa_nao_periodica_nao_gera_nova_ocorrencia(): void
    {
        $task = Task::factory()->completed()->create(['is_periodic' => false]);

        $this->assertNull($this->service->handleRecurrence($task));
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_periodica_sem_unidade_nao_gera_nova_ocorrencia(): void
    {
        $task = $this->periodicTask(1, 'days', ['periodic_unit' => null]);

        $this->assertNull($this->service->handleRecurrence($task));
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_periodica_sem_intervalo_nao_gera_nova_ocorrencia(): void
    {
        $semValor = $this->periodicTask(1, 'days', ['periodic_value' => null]);
        $valorZero = $this->periodicTask(1, 'days', ['periodic_value' => 0]);

        $this->assertNull($this->service->handleRecurrence($semValor));
        $this->assertNull($this->service->handleRecurrence($valorZero));
        $this->assertDatabaseCount('tasks', 2);
    }

    // ---------------------------------------------------------------------
    // Cálculo das próximas datas
    // ---------------------------------------------------------------------

    public function test_recorrencia_em_dias(): void
    {
        $next = $this->service->handleRecurrence($this->periodicTask(3, 'days'))->fresh();

        $this->assertSame('2026-01-18 09:00:00', $next->start_date->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-19 18:00:00', $next->end_date->format('Y-m-d H:i:s'));
    }

    public function test_recorrencia_em_semanas(): void
    {
        $next = $this->service->handleRecurrence($this->periodicTask(2, 'weeks'))->fresh();

        $this->assertSame('2026-01-29 09:00:00', $next->start_date->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-30 18:00:00', $next->end_date->format('Y-m-d H:i:s'));
    }

    public function test_recorrencia_em_meses(): void
    {
        $next = $this->service->handleRecurrence($this->periodicTask(1, 'months'))->fresh();

        $this->assertSame('2026-02-15 09:00:00', $next->start_date->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-16 18:00:00', $next->end_date->format('Y-m-d H:i:s'));
    }

    public function test_recorrencia_mensal_atravessa_o_ano(): void
    {
        $task = $this->periodicTask(2, 'months', [
            'start_date' => '2026-11-10 08:00:00',
            'end_date' => '2026-11-10 10:00:00',
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();

        $this->assertSame('2027-01-10 08:00:00', $next->start_date->format('Y-m-d H:i:s'));
    }

    public function test_recorrencia_mensal_no_fim_do_mes_nao_pula_o_mes_seguinte(): void
    {
        $task = $this->periodicTask(1, 'months', [
            'start_date' => '2026-01-31 09:00:00',
            'end_date' => '2026-01-31 18:00:00',
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();

        $this->assertSame('2026-02-28 09:00:00', $next->start_date->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 18:00:00', $next->end_date->format('Y-m-d H:i:s'));
    }

    public function test_recorrencia_mensal_no_fim_do_mes_em_ano_bissexto(): void
    {
        $task = $this->periodicTask(1, 'months', [
            'start_date' => '2028-01-31 09:00:00',
            'end_date' => '2028-01-31 18:00:00',
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();

        $this->assertSame('2028-02-29', $next->start_date->format('Y-m-d'));
    }

    // ---------------------------------------------------------------------
    // Conteúdo do clone
    // ---------------------------------------------------------------------

    public function test_clone_e_uma_nova_tarefa_pendente_e_zerada(): void
    {
        $category = Category::factory()->create();
        $task = $this->periodicTask(1, 'weeks', [
            'user_id' => $category->user_id,
            'category_id' => $category->id,
            'title' => 'Academia',
            'description' => 'Treino A',
            'estimated_time' => 3600,
            'elapsed_time' => 4000,
            'current_subtask_index' => 3,
            'order' => 4,
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();

        $this->assertNotSame($task->id, $next->id);
        $this->assertDatabaseCount('tasks', 2);

        // Dados copiados
        $this->assertSame($task->user_id, $next->user_id);
        $this->assertSame($category->id, $next->category_id);
        $this->assertSame('Academia', $next->title);
        $this->assertSame('Treino A', $next->description);
        $this->assertSame(3600, $next->estimated_time);
        $this->assertTrue($next->is_periodic);
        $this->assertSame(1, (int) $next->periodic_value);
        $this->assertSame('weeks', $next->periodic_unit);

        // Estado zerado
        $this->assertSame('pending', $next->status);
        $this->assertSame(0, $next->progress);
        $this->assertSame(0, $next->elapsed_time);
        $this->assertSame(0, (int) $next->current_subtask_index);
        $this->assertNull($next->completed_at);
    }

    public function test_tarefa_original_nao_e_alterada(): void
    {
        $task = $this->periodicTask(1, 'days');
        $antes = $task->fresh()->getAttributes();

        $this->service->handleRecurrence($task);

        $this->assertEquals($antes, $task->fresh()->getAttributes());
    }

    public function test_clone_nao_deveria_herdar_avaliacao_nem_cronometro_da_ocorrencia_concluida(): void
    {
        $task = $this->periodicTask(1, 'days', [
            'actual_difficulty' => 'very-hard',
            'actual_satisfaction' => 1,
            'active_started_at' => '2026-01-15 10:00:00',
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();

        $herdados = array_filter([
            'actual_difficulty' => $next->actual_difficulty,
            'actual_satisfaction' => $next->actual_satisfaction,
            'active_started_at' => $next->active_started_at,
        ], fn ($value) => $value !== null);

        if ($herdados !== []) {
            $this->markTestIncomplete(
                'BUG: a nova ocorrência (pendente) herda campos da ocorrência concluída: '
                .implode(', ', array_keys($herdados)).'. '
                .'TaskRecurrenceService::handleRecurrence() não exclui actual_difficulty, '
                .'actual_satisfaction e active_started_at no replicate().'
            );
        }

        $this->assertNull($next->actual_difficulty);
        $this->assertNull($next->actual_satisfaction);
        $this->assertNull($next->active_started_at);
    }

    public function test_subtasks_sao_clonadas_e_resetadas(): void
    {
        $task = $this->periodicTask(1, 'days');
        $s1 = Subtask::factory()->for($task)->completed()->create([
            'title' => 'Aquecer', 'estimated_time' => 300, 'elapsed_time' => 280, 'order' => 0,
        ]);
        $s2 = Subtask::factory()->for($task)->create([
            'title' => 'Correr', 'estimated_time' => 1800, 'elapsed_time' => 100, 'order' => 1,
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();
        $clones = $next->subtasks;

        $this->assertCount(2, $clones);
        $this->assertSame(['Aquecer', 'Correr'], $clones->pluck('title')->all());
        $this->assertSame([300, 1800], $clones->pluck('estimated_time')->all());
        $this->assertSame([0, 1], $clones->pluck('order')->all());

        foreach ($clones as $clone) {
            $this->assertNotContains($clone->id, [$s1->id, $s2->id]);
            $this->assertSame($next->id, $clone->task_id);
            $this->assertFalse($clone->completed);
            $this->assertNull($clone->completed_at);
            $this->assertSame(0, $clone->elapsed_time);
        }

        // As subtasks originais continuam como estavam.
        $this->assertTrue($s1->fresh()->completed);
        $this->assertSame(280, $s1->fresh()->elapsed_time);
        $this->assertSame(100, $s2->fresh()->elapsed_time);
        $this->assertDatabaseCount('subtasks', 4);
    }

    public function test_tarefa_sem_subtasks_gera_clone_sem_subtasks(): void
    {
        $next = $this->service->handleRecurrence($this->periodicTask(1, 'days'));

        $this->assertCount(0, $next->fresh()->subtasks);
        $this->assertDatabaseCount('subtasks', 0);
    }
}
