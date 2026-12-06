<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Cronômetro da tarefa: em andamento com tempo sempre tem de onde contar. */
class TaskTimerTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00', 'UTC'));
        $this->eu = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function tarefa(array $overrides = []): Task
    {
        return Task::factory()->create(array_merge([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'status' => 'pending',
            'start_date' => now(),
            'estimated_time' => 1800,
            'elapsed_time' => 0,
            'active_started_at' => null,
            'completed_at' => null,
        ], $overrides));
    }

    public function test_iniciar_sem_mandar_o_inicio_comeca_agora(): void
    {
        $tarefa = $this->tarefa();

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$tarefa->id}", ['status' => 'in-progress'])
            ->assertOk();

        $this->assertTrue($tarefa->fresh()->active_started_at->equalTo(now()));
    }

    public function test_iniciar_mandando_o_inicio_guarda_o_que_veio(): void
    {
        $tarefa = $this->tarefa();
        $inicio = now()->subMinutes(5);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$tarefa->id}", ['status' => 'in-progress', 'active_started_at' => $inicio->getTimestampMs()])
            ->assertOk();

        $this->assertTrue($tarefa->fresh()->active_started_at->equalTo($inicio));
    }

    public function test_editar_tarefa_em_andamento_nao_mexe_no_inicio(): void
    {
        $inicio = now()->subHour();
        $tarefa = $this->tarefa(['status' => 'in-progress', 'active_started_at' => $inicio]);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$tarefa->id}", ['title' => 'Outro título'])
            ->assertOk();

        $this->assertTrue($tarefa->fresh()->active_started_at->equalTo($inicio));
    }

    public function test_pausar_limpa_o_inicio(): void
    {
        $tarefa = $this->tarefa(['status' => 'in-progress', 'active_started_at' => now()->subMinutes(10)]);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$tarefa->id}", ['status' => 'paused', 'elapsed_time' => 600, 'active_started_at' => null])
            ->assertOk();

        $this->assertNull($tarefa->fresh()->active_started_at);
    }

    public function test_tarefa_sem_tempo_em_andamento_nao_ganha_cronometro(): void
    {
        $tarefa = $this->tarefa(['tracks_time' => false, 'estimated_time' => 0]);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$tarefa->id}", ['status' => 'in-progress'])
            ->assertOk();

        $this->assertNull($tarefa->fresh()->active_started_at);
    }
}
