<?php

namespace Tests\Feature;

use App\Models\Counter;
use App\Models\CounterEntry;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Revisão da semana ou do mês, com o que era a Performance (PRD-004, fase 2). */
class ReviewStatsTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();
        // Quarta, 18/11/2026: semana W47 (16 a 22/11)
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00', 'UTC'));
        $this->eu = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function concluida(string $quando, array $extra = []): Task
    {
        return Task::factory()->for($this->eu)->create(array_merge([
            'status'       => 'completed',
            'completed_at' => Carbon::parse($quando, 'UTC'),
            'elapsed_time' => 1800,
        ], $extra));
    }

    public function test_semana_traz_tarefas_com_estimativa_e_notas_e_a_semana_anterior(): void
    {
        $this->concluida('2026-11-17 12:00:00', ['estimated_time' => 1200, 'actual_difficulty' => 'hard', 'actual_satisfaction' => 4]);
        // Sem tempo: a estimativa não vale para "Seus tempos"
        $this->concluida('2026-11-18 09:00:00', ['tracks_time' => false, 'estimated_time' => 3600]);
        $this->concluida('2026-11-10 12:00:00');

        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/stats/review?period=week&week=2026-W47')
            ->assertOk()
            ->assertJsonPath('period_kind', 'week')
            ->assertJsonPath('period', ['start' => '2026-11-16', 'end' => '2026-11-22'])
            ->assertJsonPath('summary.total_completed', 2)
            ->assertJsonPath('summary.tasks.0.estimated_time', 1200)
            ->assertJsonPath('summary.tasks.0.actual_difficulty', 'hard')
            // Sem satisfação (ADR-019), nem a gravada antes
            ->assertJsonMissingPath('summary.tasks.0.actual_satisfaction')
            ->assertJsonPath('summary.tasks.1.estimated_time', null)
            ->assertJsonMissingPath('summary.avg_satisfaction')
            ->assertJsonPath('previous.total_completed', 1)
            ->assertJsonMissingPath('summary.tasks.0.expected_difficulty')
            ->assertJsonMissingPath('previous.tasks');
    }

    public function test_sem_periodo_e_a_semana_de_hoje(): void
    {
        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/stats/review')
            ->assertOk()
            ->assertJsonPath('key', '2026-W47');
    }

    public function test_contadores_somam_o_periodo_e_contam_os_dias_com_a_meta(): void
    {
        $agua = Counter::create(['user_id' => $this->eu->id, 'kind' => 'water', 'label' => 'Água', 'measure' => 'ml', 'daily_goal' => 2000, 'enabled' => true]);
        Counter::create(['user_id' => $this->eu->id, 'kind' => 'reading', 'label' => 'Leitura', 'measure' => 'pages', 'enabled' => false]);
        foreach ([['2026-11-16', 1500], ['2026-11-16', 600], ['2026-11-17', 900], ['2026-11-01', 5000]] as [$dia, $ml]) {
            CounterEntry::create(['counter_id' => $agua->id, 'date' => $dia, 'amount' => $ml]);
        }

        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/stats/review?period=week&week=2026-W47')
            ->assertOk()
            ->assertJsonCount(1, 'counters')
            ->assertJsonPath('counters.0.label', 'Água')
            ->assertJsonPath('counters.0.total', 3000)
            ->assertJsonPath('counters.0.goal_days', 1);

        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/stats/review?period=month&month=2026-11')
            ->assertJsonPath('counters.0.total', 8000);
    }

    public function test_performance_e_os_totais_antigos_nao_existem_mais(): void
    {
        foreach (['/api/v1/stats/performance', '/api/v1/stats/weekly-review', '/api/v1/stats/quantities', '/api/v1/stats/tags'] as $rota) {
            $this->actingAsJwt($this->eu)->getJson($rota)->assertNotFound();
        }
    }

    public function test_nao_mostra_dados_de_outra_pessoa(): void
    {
        $outra = User::factory()->create();
        Task::factory()->for($outra)->create(['status' => 'completed', 'completed_at' => Carbon::parse('2026-11-17 12:00:00', 'UTC')]);

        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/stats/review?week=2026-W47')
            ->assertJsonPath('summary.total_completed', 0);
    }
}
