<?php

namespace Tests\Feature;

use App\Models\Counter;
use App\Models\CounterEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Contadores no Início (ADR-013). */
class CounterTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eu = User::factory()->create();
    }

    private function agua(array $overrides = []): Counter
    {
        return Counter::create(array_merge([
            'user_id' => $this->eu->id, 'kind' => 'water', 'label' => 'Água',
            'measure' => 'ml', 'step' => 500, 'daily_goal' => 4000,
        ], $overrides));
    }

    private function registrar(Counter $c, int $amount, string $date = '2026-11-26')
    {
        return $this->actingAsJwt($this->eu)->postJson("/api/v1/counters/{$c->id}/entries", ['date' => $date, 'amount' => $amount]);
    }

    public function test_pronto_nasce_sem_meta_e_com_o_que_ele_faz(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/counters', ['kind' => 'reading'])
            ->assertCreated()
            ->assertJsonPath('label', 'Leitura')
            ->assertJsonPath('configured', false)
            ->assertJsonPath('measures', ['pages', 'time'])
            ->assertJsonPath('description', config('focus_areas.counters.reading.description'));
    }

    public function test_pedir_o_pronto_de_novo_liga_o_que_existe_sem_duplicar(): void
    {
        $agua = $this->agua(['enabled' => false]);

        $this->actingAsJwt($this->eu)->postJson('/api/v1/counters', ['kind' => 'water'])
            ->assertOk()
            ->assertJsonPath('id', $agua->id)
            ->assertJsonPath('enabled', true);
        $this->assertSame(1, Counter::count());
    }

    public function test_configura_a_leitura_em_tempo_e_recusa_medida_de_outro_contador(): void
    {
        $leitura = Counter::create(['user_id' => $this->eu->id, 'kind' => 'reading', 'label' => 'Leitura']);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/counters/{$leitura->id}", ['measure' => 'ml', 'step' => 900, 'daily_goal' => 1800])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('measure');

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/counters/{$leitura->id}", ['measure' => 'time', 'step' => 900, 'daily_goal' => 1800])
            ->assertOk()
            ->assertJsonPath('configured', true)
            ->assertJsonPath('daily_goal', 1800);
    }

    public function test_configurar_pela_metade_e_recusado(): void
    {
        $leitura = Counter::create(['user_id' => $this->eu->id, 'kind' => 'reading', 'label' => 'Leitura']);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/counters/{$leitura->id}", ['daily_goal' => 30])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['measure', 'step']);
    }

    public function test_tempo_cabe_num_dia(): void
    {
        $leitura = Counter::create(['user_id' => $this->eu->id, 'kind' => 'reading', 'label' => 'Leitura']);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/counters/{$leitura->id}", ['measure' => 'time', 'step' => 900, 'daily_goal' => 90000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('daily_goal');
    }

    public function test_personalizado_em_unidade_precisa_do_nome_da_unidade(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/counters', ['kind' => 'custom', 'label' => 'Passos', 'measure' => 'count', 'step' => 1000, 'daily_goal' => 8000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_label');

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/counters', ['kind' => 'custom', 'label' => 'Passos', 'measure' => 'count', 'unit_label' => 'passos', 'step' => 1000, 'daily_goal' => 8000])
            ->assertCreated()
            ->assertJsonPath('unit_label', 'passos')
            ->assertJsonPath('measures', ['ml', 'pages', 'time', 'count']);
    }

    public function test_registra_desfaz_e_nunca_fica_abaixo_de_zero(): void
    {
        $agua = $this->agua();

        $this->registrar($agua, 500)->assertCreated()->assertJsonPath('total', 500);
        $this->registrar($agua, 500)->assertJsonPath('total', 1000);
        $this->registrar($agua, -500)->assertJsonPath('total', 500);
        $this->registrar($agua, -1000)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->registrar($agua, 0)->assertUnprocessable();
        $this->assertSame(3, CounterEntry::count());
    }

    public function test_sem_configurar_nao_registra(): void
    {
        $agua = $this->agua(['daily_goal' => null, 'step' => null, 'measure' => null]);

        $this->registrar($agua, 500)->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    public function test_lista_com_o_total_de_cada_dia_do_periodo(): void
    {
        $agua = $this->agua();
        $this->registrar($agua, 500, '2026-11-24');
        $this->registrar($agua, 500, '2026-11-26');
        $this->registrar($agua, 1000, '2026-11-26');
        $this->registrar($agua, 500, '2026-11-10'); // fora do período

        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/counters?from=2026-11-20&to=2026-11-26')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('presets.0.kind', 'water')
            ->assertJsonPath('presets.1.label', 'Leitura')
            ->assertJsonPath('data.0.days', [
                ['date' => '2026-11-24', 'total' => 500],
                ['date' => '2026-11-26', 'total' => 1500],
            ]);
    }

    public function test_periodo_longo_demais_e_recusado(): void
    {
        $this->actingAsJwt($this->eu)->getJson('/api/v1/counters?from=2026-01-01&to=2026-11-26')->assertUnprocessable();
    }

    public function test_nao_mexe_no_contador_de_outra_pessoa(): void
    {
        $outra = User::factory()->create();
        $dela = Counter::create(['user_id' => $outra->id, 'kind' => 'water', 'label' => 'Água', 'measure' => 'ml', 'step' => 250, 'daily_goal' => 2000]);

        $this->registrar($dela, 250)->assertForbidden();
        $this->actingAsJwt($this->eu)->patchJson("/api/v1/counters/{$dela->id}", ['enabled' => false])->assertForbidden();
        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/counters/{$dela->id}")->assertForbidden();
        $this->actingAsJwt($this->eu)->getJson('/api/v1/counters')->assertJsonCount(0, 'data');
    }

    public function test_apagar_leva_os_registros(): void
    {
        $agua = $this->agua();
        $this->registrar($agua, 500);

        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/counters/{$agua->id}")->assertNoContent();
        $this->assertSame(0, CounterEntry::count());
    }
}
