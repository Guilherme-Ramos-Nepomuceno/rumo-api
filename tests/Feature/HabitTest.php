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

class HabitTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
    }

    public function test_excluir_esconde_o_habito_mas_mantem_o_historico(): void
    {
        $habito = Habit::factory()->for($this->eu)->create();
        $habito->checkins()->create(['date' => '2026-11-01', 'version' => 'std']);

        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/habits/{$habito->id}")->assertNoContent();

        $this->assertCount(0, $this->actingAsJwt($this->eu)->getJson('/api/v1/habits')->json());
        $this->actingAsJwt($this->eu)->getJson("/api/v1/habits/{$habito->id}")->assertNotFound();
        $this->assertSoftDeleted($habito);
        $this->assertDatabaseCount('habit_checkins', 1);
    }

    public function test_checkin_no_mesmo_dia_substitui_o_anterior(): void
    {
        $habito = Habit::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/habits/{$habito->id}/checkins", ['date' => '2026-11-02', 'version' => 'min'])
            ->assertCreated();
        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/habits/{$habito->id}/checkins", ['date' => '2026-11-02', 'version' => 'full'])
            ->assertOk()
            ->assertJson(['version' => 'full']);

        $this->assertDatabaseCount('habit_checkins', 1);
    }

    public function test_checkin_sem_data_usa_o_dia_do_usuario(): void
    {
        // 01:00 UTC ainda é dia 1 em São Paulo
        Carbon::setTestNow('2026-11-02 01:00:00');
        $habito = Habit::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->postJson("/api/v1/habits/{$habito->id}/checkins", ['version' => 'std'])
            ->assertCreated()
            ->assertJson(['date' => '2026-11-01']);

        Carbon::setTestNow();
    }

    public function test_checkin_valida_versao(): void
    {
        $habito = Habit::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/habits/{$habito->id}/checkins", ['version' => 'metade'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['version']);
    }

    /** ADR-019: o check-in não tem mais satisfação; a que vier é ignorada e nada volta. */
    public function test_checkin_ignora_a_satisfacao_e_nao_a_devolve(): void
    {
        $habito = Habit::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/habits/{$habito->id}/checkins", ['date' => '2026-11-02', 'version' => 'std', 'actual_satisfaction' => 4, 'rating_source' => 'asked'])
            ->assertCreated()
            ->assertJsonMissingPath('actual_satisfaction')
            ->assertJsonMissingPath('rating_source');

        $this->assertDatabaseHas('habit_checkins', ['habit_id' => $habito->id, 'actual_satisfaction' => null, 'rating_source' => null]);
    }

    public function test_listagem_de_checkins_filtra_pelo_periodo(): void
    {
        $habito = Habit::factory()->for($this->eu)->create();
        foreach (['2026-10-30', '2026-10-31', '2026-11-01'] as $dia) {
            $habito->checkins()->create(['date' => $dia, 'version' => 'std']);
        }

        $datas = collect($this->actingAsJwt($this->eu)
            ->getJson("/api/v1/habits/{$habito->id}/checkins?from=2026-10-31&to=2026-11-01")
            ->assertOk()
            ->json())->pluck('date');

        $this->assertEquals(['2026-11-01', '2026-10-31'], $datas->all());
    }

    public function test_tarefa_pode_ser_vinculada_ao_habito(): void
    {
        $habito = Habit::factory()->for($this->eu)->create();

        $id = $this->actingAsJwt($this->eu)->postJson('/api/v1/tasks', [
            'title' => 'Caminhar 15 minutos',
            'start_date' => '2026-11-09',
            'end_date' => '2026-11-09',
            'is_periodic' => true,
            'periodic_value' => 1,
            'periodic_unit' => 'days',
            'habit_id' => $habito->id,
        ])->assertCreated()->assertJsonPath('data.habit_id', $habito->id)->json('data.id');

        $this->assertSame($habito->id, Task::find($id)->habit_id);
    }

    // Sem hábito de largar (ADR-018): todo hábito é de construir
    public function test_nao_ha_mais_habito_de_largar(): void
    {
        $habito = $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/habits', ['title' => 'Celular na cama', 'direction' => 'quit', 'cue_place' => 'cama'])
            ->assertCreated()
            ->assertJsonMissingPath('direction')
            ->assertJsonMissingPath('cue_place')
            ->json('id');

        $url = "/api/v1/habits/{$habito}/checkins";
        $this->actingAsJwt($this->eu)->postJson($url, ['version' => 'clean'])->assertUnprocessable();
        $this->actingAsJwt($this->eu)->postJson($url, ['version' => 'slip'])->assertUnprocessable();
        $this->actingAsJwt($this->eu)->postJson($url, ['version' => 'std', 'note' => 'ansioso'])
            ->assertCreated()
            ->assertJsonMissingPath('note');
    }

    public function test_migracao_apaga_os_habitos_de_largar_e_mantem_os_de_construir(): void
    {
        $migration = require database_path('migrations/2026_12_06_120000_remove_habitos_de_largar.php');
        $migration->down();

        $construir = Habit::factory()->for($this->eu)->create();
        $largar = Habit::factory()->for($this->eu)->create();
        DB::table('habits')->where('id', $largar->id)->update(['direction' => 'quit']);
        $construir->checkins()->create(['date' => '2026-11-01', 'version' => 'std']);
        DB::table('habit_checkins')->insert(['id' => (string) Str::uuid(), 'habit_id' => $largar->id, 'date' => '2026-11-01', 'version' => 'slip', 'cue_place' => 'cama', 'created_at' => now(), 'updated_at' => now()]);
        $tarefa = Task::factory()->for($this->eu)->create(['habit_id' => $largar->id, 'status' => 'completed']);
        foreach ([['habit', $construir->id], ['habit', $largar->id], ['habit-week', $largar->id]] as [$kind, $target]) {
            DB::table('share_links')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->eu->id, 'token' => Str::random(32), 'kind' => $kind, 'target_id' => $target, 'includes' => '[]', 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);
        }

        $migration->up();

        $this->assertSame([$construir->id], DB::table('habits')->pluck('id')->all());
        $this->assertSame(['std'], DB::table('habit_checkins')->pluck('version')->all());
        $this->assertSame([$construir->id], DB::table('share_links')->pluck('target_id')->all());
        $this->assertNull(Task::find($tarefa->id)->habit_id);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('habits', 'direction'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('habit_checkins', 'cue_place'));
    }
}
