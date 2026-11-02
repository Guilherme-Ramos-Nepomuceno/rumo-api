<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Datas gravadas em UTC, agrupadas e filtradas pelo dia do usuário (X-Timezone).
 */
class StatsTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function concluida(string $completedAtUtc, array $attrs = []): Task
    {
        return Task::factory()->for($this->user)->create(array_merge([
            'status' => 'completed',
            'completed_at' => $completedAtUtc,
        ], $attrs));
    }

    public function test_conclusao_as_22h30_em_sao_paulo_conta_no_proprio_dia(): void
    {
        // 01:30 UTC do dia 10 = 22:30 do dia 09 em São Paulo
        $this->concluida('2026-03-10 01:30:00');

        $doDia = fn (string $tz) => $this->actingAsJwt($this->user)
            ->withHeader('X-Timezone', $tz)
            ->getJson('/api/v1/stats/activity?start_date=2026-03-01&end_date=2026-03-31')
            ->assertOk()
            ->json('data.0.date');

        $this->assertSame('2026-03-09', $doDia('America/Sao_Paulo'));
        $this->assertSame('2026-03-10', $doDia('UTC'));
    }

    public function test_sem_header_usa_o_fuso_padrao_e_header_invalido_e_ignorado(): void
    {
        $this->concluida('2026-03-10 01:30:00');

        $this->actingAsJwt($this->user)
            ->getJson('/api/v1/stats/activity?start_date=2026-03-01&end_date=2026-03-31')
            ->assertJsonPath('data.0.date', '2026-03-09');
        $this->actingAsJwt($this->user)
            ->withHeader('X-Timezone', 'Fuso/Inventado')
            ->getJson('/api/v1/stats/activity?start_date=2026-03-01&end_date=2026-03-31')
            ->assertJsonPath('data.0.date', '2026-03-09');
    }

    public function test_performance_usa_o_dia_e_o_mes_do_usuario(): void
    {
        // 02:00 UTC de 01/04 = 23:00 de 31/03 em São Paulo: pertence a março
        $this->concluida('2026-04-01 02:00:00');

        $this->actingAsJwt($this->user)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->getJson('/api/v1/stats/performance?month=2026-03')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date', '2026-03-31');
        $this->actingAsJwt($this->user)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->getJson('/api/v1/stats/performance?month=2026-04')
            ->assertJsonCount(0, 'data');
    }

    public function test_performance_aplica_o_filtro_de_categoria(): void
    {
        $minha = Category::factory()->for($this->user)->create();
        $this->concluida('2026-03-10 12:00:00', ['category_id' => $minha->id]);
        $this->concluida('2026-03-11 12:00:00');

        $this->actingAsJwt($this->user)
            ->getJson("/api/v1/stats/performance?month=2026-03&category_id={$minha->id}")
            ->assertJsonCount(1, 'data');
    }

    public function test_filtro_por_categoria_nao_usa_categoria_de_outro_usuario(): void
    {
        $outro = User::factory()->create();
        Category::factory()->for($outro)->create(['label' => 'Projetos']);
        $minha = Category::factory()->for($this->user)->create(['label' => 'Projetos']);
        $this->concluida('2026-03-10 12:00:00', ['category_id' => $minha->id]);

        $this->actingAsJwt($this->user)
            ->getJson('/api/v1/stats/activity?start_date=2026-03-01&end_date=2026-03-31&category_id=Projetos')
            ->assertJsonCount(1, 'data');
    }

    public function test_revisao_semanal_usa_a_semana_do_usuario(): void
    {
        // Domingo 15/03 às 23:30 em São Paulo (02:30 UTC de segunda 16/03): é da W11
        $this->concluida('2026-03-16 02:30:00');

        $this->actingAsJwt($this->user)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->getJson('/api/v1/stats/weekly-review?week=2026-W11')
            ->assertOk()
            ->assertJsonPath('summary.total_completed', 1)
            ->assertJsonPath('summary.tasks.0.completed_at', '2026-03-15');
    }

    public function test_historico_inclui_o_ultimo_dia_do_filtro(): void
    {
        $this->concluida('2026-03-09 18:00:00');

        $this->actingAsJwt($this->user)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->getJson('/api/v1/tasks/history?start_date=2026-03-09&end_date=2026-03-09')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_historico_traz_os_totais_de_todas_as_paginas(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->concluida('2026-03-10 12:00:00', ['elapsed_time' => 60, 'actual_satisfaction' => $i < 20 ? 4 : null]);
        }

        $this->actingAsJwt($this->user)
            ->getJson('/api/v1/tasks/history')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('stats.total', 25)
            ->assertJsonPath('stats.total_time_seconds', 1500)
            ->assertJsonPath('stats.avg_satisfaction', 4);
    }
}
