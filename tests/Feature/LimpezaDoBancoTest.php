<?php

namespace Tests\Feature;

use App\Models\Habit;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Limpeza do banco: o que a rotina leve (ADR-016) e a ADR-019 tiraram do app
 * sai do banco. O que ainda tem regra viva fica.
 */
class LimpezaDoBancoTest extends TestCase
{
    use RefreshDatabase;

    private const APAGADAS = [
        'tasks' => [
            'expected_difficulty', 'expected_satisfaction', 'actual_satisfaction',
            'quantity_target', 'quantity_unit', 'quantity_done',
            'deliverable', 'recipient_name', 'recipient_email', 'tags', 'habit_id',
        ],
        'subtasks' => ['sets', 'reps', 'load', 'optimistic_time', 'pessimistic_time'],
        'users' => ['rating_preference', 'estimate_untimed', 'rate_satisfaction'],
        'habits' => [
            'identity_statement', 'stage', 'rupture_note', 'importance', 'confidence',
            'com_b_gap', 'wish', 'outcome', 'obstacle', 'temptation_bundle',
            'mental_effort', 'physical_effort', 'graduated_at', 'anchor_habit_id',
            'revisit_on', 'needs_smaller', 'suggest_downgrade', 'friction_plan', 'immediate_reward',
        ],
        'habit_checkins' => ['expected_satisfaction', 'actual_satisfaction', 'rating_source'],
    ];

    private const MANTIDAS = [
        'tasks' => ['rating_source', 'actual_difficulty', 'tracks_time', 'comments', 'series_id'],
        'subtasks' => ['done_criteria', 'difficulty', 'skipped'],
        'users' => ['rate_difficulty', 'focus_areas', 'streak_days'],
        'habits' => ['environment_cue', 'if_then_plan', 'weekly_target', 'quantity_unit', 'tracks_time', 'paused_at'],
        'habit_checkins' => ['version', 'quantity', 'elapsed_seconds'],
        'categories' => ['is_recovery', 'quadrant', 'archived_at'],
    ];

    public function test_tabelas_sem_uso_foram_apagadas(): void
    {
        foreach (['automaticity_assessments', 'energy_checkins', 'rating_memories', 'stamina_settings', 'habit_inventory_items'] as $tabela) {
            $this->assertFalse(Schema::hasTable($tabela), $tabela);
        }
        $this->assertTrue(Schema::hasTable('energy_levels'));
    }

    public function test_colunas_sem_uso_foram_apagadas_e_as_vivas_ficaram(): void
    {
        foreach (self::APAGADAS as $tabela => $colunas) {
            foreach ($colunas as $coluna) {
                $this->assertFalse(Schema::hasColumn($tabela, $coluna), "{$tabela}.{$coluna}");
            }
        }
        foreach (self::MANTIDAS as $tabela => $colunas) {
            foreach ($colunas as $coluna) {
                $this->assertTrue(Schema::hasColumn($tabela, $coluna), "{$tabela}.{$coluna}");
            }
        }
    }

    public function test_tarefa_antiga_de_habito_deixa_de_ser_periodica(): void
    {
        $limpeza = require database_path('migrations/2026_12_07_120000_limpeza_do_banco.php');
        $limpeza->down();

        $eu = User::factory()->create();
        $habito = Habit::factory()->for($eu)->create();
        $deHabito = Task::factory()->for($eu)->periodic(1, 'days')->create();
        $comum = Task::factory()->for($eu)->periodic(1, 'days')->create();
        DB::table('tasks')->where('id', $deHabito->id)->update(['habit_id' => $habito->id]);

        $limpeza->up();

        $this->assertFalse((bool) Task::find($deHabito->id)->is_periodic);
        $this->assertTrue((bool) Task::find($comum->id)->is_periodic);
    }
}
