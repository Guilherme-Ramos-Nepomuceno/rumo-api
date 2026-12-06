<?php

namespace Tests\Feature;

use App\Models\Habit;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Rotina leve (PRD-004, fases 3 e 4): energia do dia no lugar da Estamina e
 * hábito sem funil, ativo ou pausado, que não vira tarefa.
 */
class RotinaLeveTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', config('app.user_timezone')));
        $this->eu = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Energia ──────────────────────────────────────────────────────────────

    public function test_energia_e_uma_resposta_por_dia_e_responder_de_novo_troca(): void
    {
        $this->actingAsJwt($this->eu)->putJson('/api/v1/energy', ['level' => 'low'])
            ->assertCreated()
            ->assertExactJson(['date' => '2026-12-03', 'level' => 'low']);
        $this->actingAsJwt($this->eu)->putJson('/api/v1/energy', ['level' => 'good'])
            ->assertOk()
            ->assertJsonPath('level', 'good');

        $this->assertDatabaseCount('energy_levels', 1);
        $this->actingAsJwt($this->eu)->getJson('/api/v1/energy?from=2026-12-01')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.level', 'good');
    }

    public function test_energia_so_aceita_tres_respostas_e_e_de_cada_um(): void
    {
        $this->actingAsJwt($this->eu)->putJson('/api/v1/energy', ['level' => 'sobrecarga'])->assertUnprocessable();

        $outra = User::factory()->create();
        $this->actingAsJwt($outra)->putJson('/api/v1/energy', ['level' => 'low'])->assertCreated();
        $this->actingAsJwt($this->eu)->getJson('/api/v1/energy')->assertJsonCount(0);
    }

    public function test_revisao_conta_os_dias_de_pouca_energia(): void
    {
        foreach (['2026-11-30' => 'low', '2026-12-01' => 'normal', '2026-12-02' => 'low'] as $dia => $nivel) {
            $this->actingAsJwt($this->eu)->putJson('/api/v1/energy', ['date' => $dia, 'level' => $nivel]);
        }

        $this->actingAsJwt($this->eu)->getJson('/api/v1/stats/review?week=2026-W49')
            ->assertJsonPath('summary.low_energy_days', 2);
    }

    public function test_estamina_e_atividades_sem_tempo_nao_existem_mais(): void
    {
        foreach (['/api/v1/stamina/today', '/api/v1/stamina/settings', '/api/v1/settings/tracking', '/api/v1/energy-checkins'] as $rota) {
            $this->actingAsJwt($this->eu)->getJson($rota)->assertNotFound();
        }
    }

    // ── Hábitos ──────────────────────────────────────────────────────────────

    public function test_habito_nasce_ativo_desde_hoje_sem_campos_do_funil(): void
    {
        $this->actingAsJwt($this->eu)->postJson('/api/v1/habits', [
            'title' => 'Beber água ao acordar',
            'if_then_plan' => 'Depois de levantar, eu bebo um copo',
            'min_version' => 'Um gole', 'std_version' => '1 copo',
            // Campos do funil antigo são ignorados
            'stage' => 'contemplating', 'importance' => 3, 'identity_statement' => 'x',
        ])
            ->assertCreated()
            ->assertJsonPath('paused', false)
            ->assertJsonPath('start_date', '2026-12-03')
            ->assertJsonPath('if_then_plan', 'Depois de levantar, eu bebo um copo')
            ->assertJsonMissingPath('stage')
            ->assertJsonMissingPath('importance')
            ->assertJsonMissingPath('automaticity_score');
    }

    public function test_pausar_e_retomar(): void
    {
        $id = $this->actingAsJwt($this->eu)->postJson('/api/v1/habits', ['title' => 'Meditar'])->json('id');

        $this->actingAsJwt($this->eu)->putJson("/api/v1/habits/{$id}", ['paused' => true])->assertJsonPath('paused', true);
        $this->assertNotNull(Habit::find($id)->paused_at);
        $this->actingAsJwt($this->eu)->putJson("/api/v1/habits/{$id}", ['paused' => false])->assertJsonPath('paused', false);
    }

    public function test_sem_vagas_varios_habitos_ativos_ao_mesmo_tempo(): void
    {
        foreach (range(1, 4) as $i) {
            $this->actingAsJwt($this->eu)->postJson('/api/v1/habits', ['title' => "Hábito {$i}"])->assertCreated();
        }
        $this->assertSame(4, Habit::where('user_id', $this->eu->id)->whereNull('paused_at')->count());
    }

    public function test_ativar_questionario_e_inventario_nao_existem_mais(): void
    {
        $id = $this->actingAsJwt($this->eu)->postJson('/api/v1/habits', ['title' => 'Ler'])->json('id');

        $this->actingAsJwt($this->eu)->postJson("/api/v1/habits/{$id}/activate")->assertNotFound();
        $this->actingAsJwt($this->eu)->getJson("/api/v1/habits/{$id}/assessments")->assertNotFound();
        $this->actingAsJwt($this->eu)->getJson('/api/v1/habit-inventory')->assertNotFound();
        $this->assertSame(0, Task::where('user_id', $this->eu->id)->count());
    }

    public function test_tarefa_antiga_de_habito_termina_sem_gerar_a_proxima(): void
    {
        $habit = Habit::factory()->for($this->eu)->create();
        $task = Task::factory()->for($this->eu)->periodic(1, 'days')->create(['habit_id' => $habit->id]);

        $this->actingAsJwt($this->eu)->postJson("/api/v1/tasks/{$task->id}/complete")->assertOk();

        $this->assertSame(0, Task::where('user_id', $this->eu->id)->where('status', 'pending')->count());
    }

    // ── Migração ─────────────────────────────────────────────────────────────

    public function test_migracao_leva_energia_pausa_o_funil_e_tira_a_tarefa_de_habito_nao_tocada(): void
    {
        // A remoção do largar veio depois e tira a coluna direction que esta migração lê
        $semLargar = require database_path('migrations/2026_12_06_120000_remove_habitos_de_largar.php');
        $semLargar->down();
        $migration = require database_path('migrations/2026_12_03_120000_rotina_leve_energia_e_habitos.php');
        $migration->down();

        $now = now();
        $checkin = fn (string $date, string $period, int $p, int $m) => DB::table('energy_checkins')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->eu->id, 'date' => $date, 'period' => $period,
            'physical' => $p, 'mental' => $m, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $checkin('2026-12-01', 'am', 5, 5);
        $checkin('2026-12-01', 'pm', 1, 2); // a tarde vale
        $checkin('2026-12-02', 'am', 3, 4);

        $preparando = Habit::factory()->for($this->eu)->create();
        $emPratica = Habit::factory()->for($this->eu)->create();
        DB::table('habits')->where('id', $preparando->id)->update(['stage' => 'preparing']);
        DB::table('habits')->where('id', $emPratica->id)->update(['stage' => 'acting']);

        $intocada = Task::factory()->for($this->eu)->periodic(1, 'days')->create(['habit_id' => $emPratica->id, 'status' => 'pending', 'elapsed_time' => 0]);
        $tocada = Task::factory()->for($this->eu)->periodic(1, 'days')->create(['habit_id' => $emPratica->id, 'status' => 'in-progress', 'elapsed_time' => 120]);
        $feita = Task::factory()->for($this->eu)->create(['habit_id' => $emPratica->id, 'status' => 'completed', 'completed_at' => $now]);

        $migration->up();
        $semLargar->up();

        $this->assertSame(
            ['2026-12-01' => 'low', '2026-12-02' => 'normal'],
            DB::table('energy_levels')->where('user_id', $this->eu->id)->orderBy('date')->pluck('level', 'date')->mapWithKeys(fn ($l, $d) => [substr($d, 0, 10) => $l])->all(),
        );
        $this->assertNotNull(DB::table('habits')->where('id', $preparando->id)->value('paused_at'));
        $this->assertNull(DB::table('habits')->where('id', $emPratica->id)->value('paused_at'));
        $this->assertNull(Task::find($intocada->id));
        $this->assertFalse((bool) Task::find($tocada->id)->is_periodic);
        $this->assertNotNull(Task::find($feita->id));
    }
}
