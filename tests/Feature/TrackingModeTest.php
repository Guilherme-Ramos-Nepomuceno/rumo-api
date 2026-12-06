<?php

namespace Tests\Feature;

use App\Models\Habit;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskRecurrenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Registro com ou sem tempo, e quantidade (PRD-001, fase 2; ADR-010). */
class TrackingModeTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00', config('app.user_timezone')));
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
            'estimated_time' => 0,
            'completed_at' => null,
        ], $overrides));
    }

    private function agua(array $overrides = []): Task
    {
        return $this->tarefa(array_merge(['title' => 'Beber água', 'tracks_time' => false, 'quantity_target' => 8, 'quantity_unit' => 'copos'], $overrides));
    }

    public function test_tarefa_sem_tempo_nao_aceita_mais_quantidade(): void
    {
        // Sem quantidade na tarefa (PRD-004, fase 5): contar é do contador ou do hábito
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks', [
                'title' => 'Beber água',
                'start_date' => '2026-11-18',
                'end_date' => '2026-11-18',
                'tracks_time' => false,
                'quantity_target' => 8,
                'quantity_unit' => 'copos',
            ])
            ->assertCreated()
            ->assertJsonPath('data.tracks_time', false)
            ->assertJsonPath('data.quantity_target', null)
            ->assertJsonPath('data.quantity_unit', null);
    }

    public function test_tarefa_criada_sem_dizer_nada_anota_tempo(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks', ['title' => 'Relatório', 'start_date' => '2026-11-18', 'end_date' => '2026-11-18'])
            ->assertCreated()
            ->assertJsonPath('data.tracks_time', true)
            ->assertJsonPath('data.quantity_target', null);
    }

    public function test_tarefa_antiga_com_quantidade_mostra_o_que_registrou_e_nao_tem_mais_incremento(): void
    {
        $task = $this->agua(['quantity_done' => 5]);

        $this->actingAsJwt($this->eu)->postJson("/api/v1/tasks/{$task->id}/increment", ['amount' => 1])->assertNotFound();
        // Editar a tarefa não apaga o que foi contado
        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$task->id}", ['title' => 'Beber água', 'quantity_target' => null, 'quantity_done' => 1])
            ->assertOk()
            ->assertJsonPath('data.quantity_target', 8)
            ->assertJsonPath('data.quantity_done', 5);
    }

    public function test_proxima_ocorrencia_de_tarefa_antiga_com_quantidade_e_comum(): void
    {
        $task = $this->agua(['quantity_done' => 8, 'is_periodic' => true, 'periodic_value' => 1, 'periodic_unit' => 'days', 'end_date' => now()]);

        $next = app(TaskRecurrenceService::class)->handleRecurrence($task)->fresh();

        $this->assertNull($next->quantity_target);
        $this->assertNull($next->quantity_unit);
        $this->assertFalse($next->tracks_time);
    }

    public function test_checkin_guarda_a_quantidade(): void
    {
        $habito = Habit::create(['user_id' => $this->eu->id, 'title' => 'Beber água', 'stage' => 'acting', 'quantity_unit' => 'copos']);

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/habits/{$habito->id}/checkins", ['date' => '2026-11-18', 'version' => 'std', 'quantity' => 8])
            ->assertCreated()
            ->assertJsonPath('quantity', 8);
    }
}
