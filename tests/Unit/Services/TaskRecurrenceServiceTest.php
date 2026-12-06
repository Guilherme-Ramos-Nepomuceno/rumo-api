<?php

namespace Tests\Unit\Services;

use App\Models\Category;
use App\Models\Subtask;
use App\Models\Task;
use App\Services\TaskRecurrenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskRecurrenceServiceTest extends TestCase
{
    use RefreshDatabase;

    private TaskRecurrenceService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TaskRecurrenceService;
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

    public function test_tarefa_original_so_ganha_a_serie(): void
    {
        $task = $this->periodicTask(1, 'days');
        $antes = $task->fresh()->getAttributes();

        $next = $this->service->handleRecurrence($task);

        // A primeira ocorrência vira a série (PRD-002, seção 5); nada mais muda nela
        $depois = $task->fresh()->getAttributes();
        $this->assertSame($task->id, $depois['series_id']);
        $this->assertSame($task->id, $next->series_id);
        unset($antes['series_id'], $depois['series_id'], $antes['updated_at'], $depois['updated_at']);
        $this->assertEquals($antes, $depois);
    }

    public function test_clone_nao_herda_avaliacao_nem_cronometro_da_ocorrencia_concluida(): void
    {
        $task = $this->periodicTask(1, 'days', [
            'actual_difficulty' => 'very-hard',
            'actual_satisfaction' => 1,
            'active_started_at' => '2026-01-15 10:00:00',
            'expected_difficulty' => 'hard',
            'expected_satisfaction' => 5,
        ]);

        $next = $this->service->handleRecurrence($task)->fresh();

        // Sem notas esperadas (PRD-004, fase 1): a da série antiga não passa adiante.
        $this->assertNull($next->expected_difficulty);
        $this->assertNull($next->expected_satisfaction);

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

    // ---------------------------------------------------------------------
    // Semanal em dias escolhidos (ex.: segunda e domingo)
    // ---------------------------------------------------------------------

    public function test_proximo_dia_escolhido_na_mesma_semana_ou_na_seguinte(): void
    {
        // Segunda (1) e domingo (0): de domingo vai a segunda; de segunda, ao domingo seguinte
        $this->assertSame(1, TaskRecurrenceService::daysToNextWeekly(0, [1, 0], 1));
        $this->assertSame(6, TaskRecurrenceService::daysToNextWeekly(1, [1, 0], 1));
        // Segunda, quarta e sexta: de quarta vai a sexta; de sexta, à segunda
        $this->assertSame(2, TaskRecurrenceService::daysToNextWeekly(3, [1, 3, 5], 1));
        $this->assertSame(3, TaskRecurrenceService::daysToNextWeekly(5, [1, 3, 5], 1));
        // A cada 2 semanas: depois do último dia da semana, pula uma
        $this->assertSame(10, TaskRecurrenceService::daysToNextWeekly(5, [1, 5], 2));
        $this->assertSame(4, TaskRecurrenceService::daysToNextWeekly(1, [1, 5], 2));
        // Sem dias escolhidos, o mesmo dia N semanas depois
        $this->assertSame(7, TaskRecurrenceService::daysToNextWeekly(4, [], 1));
        $this->assertSame(14, TaskRecurrenceService::daysToNextWeekly(4, [], 2));
    }

    public function test_semanal_em_dias_escolhidos_vai_ao_proximo_dia_no_fuso_da_pessoa(): void
    {
        // Prazo segunda, 30/11, à meia-noite em São Paulo (03:00 UTC)
        $task = $this->periodicTask(1, 'weeks', [
            'start_date' => '2026-11-30 03:00:00',
            'end_date' => '2026-11-30 03:00:00',
            'periodic_weekdays' => [0, 1],
        ]);

        $next = $this->service->handleRecurrence($task, 'America/Sao_Paulo');
        $this->assertSame('2026-12-06 03:00:00', $next->end_date->format('Y-m-d H:i:s'));
        $this->assertSame([0, 1], $next->periodic_weekdays);

        $after = $this->service->handleRecurrence($next->fresh(), 'America/Sao_Paulo');
        $this->assertSame('2026-12-07 03:00:00', $after->end_date->format('Y-m-d H:i:s'));
    }

    public function test_dias_da_semana_so_valem_na_recorrencia_semanal(): void
    {
        $diaria = $this->periodicTask(1, 'days', ['periodic_weekdays' => [1, 3]]);
        $semanal = $this->periodicTask(1, 'weeks', ['periodic_weekdays' => [5, 1, 5]]);
        $vazia = $this->periodicTask(1, 'weeks', ['periodic_weekdays' => []]);

        $this->assertNull($diaria->fresh()->periodic_weekdays);
        $this->assertSame([1, 5], $semanal->fresh()->periodic_weekdays);
        $this->assertNull($vazia->fresh()->periodic_weekdays);
    }
}
