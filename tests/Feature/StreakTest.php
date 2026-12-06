<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Habit;
use App\Models\HabitCheckin;
use App\Models\Task;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sequência do Início e das atividades recorrentes (PRD-002, seção 5). */
class StreakTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_padrao_e_segunda_a_sexta_so_para_quem_escolheu_so_trabalho(): void
    {
        $trabalho = User::factory()->create(['focus_areas' => ['work']]);
        $misto = User::factory()->create(['focus_areas' => ['work', 'health']]);
        $geral = User::factory()->create(['focus_areas' => null]);

        $this->actingAsJwt($trabalho)->getJson('/api/v1/settings/streak')->assertExactJson(['streak_days' => 'weekdays']);
        $this->actingAsJwt($misto)->getJson('/api/v1/settings/streak')->assertExactJson(['streak_days' => 'all']);
        $this->actingAsJwt($geral)->getJson('/api/v1/settings/streak')->assertExactJson(['streak_days' => 'all']);
    }

    public function test_a_escolha_da_pessoa_vale_sobre_o_padrao_e_so_aceita_as_tres_opcoes(): void
    {
        $user = User::factory()->create(['focus_areas' => ['work']]);

        $this->actingAsJwt($user)->putJson('/api/v1/settings/streak', ['streak_days' => 'mon_sat'])
            ->assertOk()->assertExactJson(['streak_days' => 'mon_sat']);
        $this->actingAsJwt($user)->putJson('/api/v1/settings/streak', ['streak_days' => 'sundays'])
            ->assertUnprocessable();

        $this->assertSame('mon_sat', $user->fresh()->streak_days);
    }

    public function test_dias_com_conclusao_juntam_tarefas_e_habitos_feitos_no_fuso_da_pessoa(): void
    {
        Carbon::setTestNow('2026-11-29 15:00:00');
        $user = User::factory()->create();
        // 01:30 UTC do dia 28 ainda é dia 27 em São Paulo
        Task::factory()->for($user)->create(['status' => 'completed', 'completed_at' => '2026-11-28 01:30:00']);
        Task::factory()->for($user)->create(['status' => 'pending', 'completed_at' => null]);
        $habit = Habit::factory()->for($user)->create();
        HabitCheckin::create(['habit_id' => $habit->id, 'date' => '2026-11-25', 'version' => 'min']);
        HabitCheckin::create(['habit_id' => $habit->id, 'date' => '2026-11-26', 'version' => 'skip']);
        $alheio = Habit::factory()->for(User::factory())->create();
        HabitCheckin::create(['habit_id' => $alheio->id, 'date' => '2026-11-24', 'version' => 'full']);

        $this->actingAsJwt($user)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->getJson('/api/v1/stats/streak')
            ->assertOk()
            ->assertJsonPath('streak_days', 'all')
            ->assertJsonPath('days', ['2026-11-25', '2026-11-27'])
            ->assertJsonPath('recurring', []);
    }

    public function test_ocorrencias_de_uma_tarefa_periodica_formam_uma_serie(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->periodic(1, 'weeks')->create([
            'start_date' => '2026-11-16', 'end_date' => '2026-11-16',
        ]);

        $this->actingAsJwt($user)->postJson("/api/v1/tasks/{$task->id}/complete", [])->assertOk();
        $second = $user->tasks()->where('status', 'pending')->sole();
        $this->actingAsJwt($user)->postJson("/api/v1/tasks/{$second->id}/complete", [])->assertOk();

        $this->assertSame([$task->id], $user->tasks()->distinct()->pluck('series_id')->all());

        $response = $this->actingAsJwt($user)->getJson('/api/v1/stats/streak')->assertOk();
        $this->assertSame($task->id, $response->json('recurring.0.series_id'));
        $occurrences = $response->json('recurring.0.occurrences');
        $this->assertCount(3, $occurrences);
        // Da mais recente (a pendente) para a primeira
        $this->assertNull($occurrences[0]['completed_at']);
        $this->assertStringStartsWith('2026-11-30', $occurrences[0]['due']);
        $this->assertNotNull($occurrences[2]['completed_at']);
        $this->assertStringStartsWith('2026-11-16', $occurrences[2]['due']);

        $this->actingAsJwt($user)->getJson("/api/v1/tasks/{$second->id}")->assertJsonPath('data.series_id', $task->id);
    }

    public function test_migracao_reconstroi_a_serie_das_ocorrencias_antigas(): void
    {
        $user = User::factory()->create();
        $first = Task::factory()->for($user)->periodic(1, 'days')->create(['title' => 'Revisão', 'start_date' => '2026-11-01']);
        $next = Task::factory()->for($user)->periodic(1, 'days')->create(['title' => 'Revisão', 'start_date' => '2026-11-02']);
        $other = Task::factory()->for($user)->periodic(2, 'days')->create(['title' => 'Revisão', 'start_date' => '2026-11-01']);
        $single = Task::factory()->for($user)->create(['title' => 'Revisão']);

        $migration = require database_path('migrations/2026_11_29_150000_add_series_id_to_tasks.php');
        $migration->down();
        $migration->up();

        $this->assertSame($first->id, $first->fresh()->series_id);
        $this->assertSame($first->id, $next->fresh()->series_id);
        $this->assertSame($other->id, $other->fresh()->series_id);
        $this->assertNull($single->fresh()->series_id);
    }

    public function test_migracao_arquiva_as_categorias_agua_e_leitura_sem_apagar(): void
    {
        $user = User::factory()->create();
        $agua = Category::factory()->for($user)->create(['label' => 'Água']);
        $leitura = Category::factory()->for($user)->create(['label' => ' leitura ']);
        $estudo = Category::factory()->for($user)->create(['label' => 'Estudo']);
        $task = Task::factory()->for($user)->create(['category_id' => $agua->id, 'status' => 'completed', 'completed_at' => now()]);

        $migration = require database_path('migrations/2026_11_29_130000_add_archived_at_to_categories.php');
        $migration->down();
        $migration->up();

        $this->assertNotNull($agua->fresh()->archived_at);
        $this->assertNotNull($leitura->fresh()->archived_at);
        $this->assertNull($estudo->fresh()->archived_at);
        $this->assertSame($agua->id, $task->fresh()->category_id);

        // A lista ainda traz a arquivada, marcada, para o histórico mostrar o nome
        $categories = collect($this->actingAsJwt($user)->getJson('/api/v1/categories')->assertOk()->json('data'))->keyBy('label');
        $this->assertTrue($categories['Água']['archived']);
        $this->assertFalse($categories['Estudo']['archived']);
    }
}
