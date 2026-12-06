<?php

namespace Tests\Feature\Authorization;

use App\Models\Habit;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HabitAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    private User $outro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
        $this->outro = User::factory()->create();
    }

    public function test_listagem_traz_apenas_habitos_do_usuario(): void
    {
        $meu = Habit::factory()->for($this->eu)->create();
        $alheio = Habit::factory()->for($this->outro)->create();

        $ids = collect($this->actingAsJwt($this->eu)->getJson('/api/v1/habits')->assertOk()->json())
            ->pluck('id');

        $this->assertTrue($ids->contains($meu->id));
        $this->assertFalse($ids->contains($alheio->id));
    }

    public function test_nao_ve_edita_nem_exclui_habito_de_outro_usuario(): void
    {
        $alheio = Habit::factory()->for($this->outro)->create(['title' => 'Original']);

        $this->actingAsJwt($this->eu)->getJson("/api/v1/habits/{$alheio->id}")->assertForbidden();
        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/habits/{$alheio->id}", ['title' => 'Invadido'])
            ->assertForbidden();
        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/habits/{$alheio->id}")->assertForbidden();

        $this->assertSame('Original', $alheio->fresh()->title);
        $this->assertNotSoftDeleted($alheio);
    }

    public function test_nao_le_nem_registra_checkins_em_habito_de_outro_usuario(): void
    {
        $alheio = Habit::factory()->for($this->outro)->create();

        $this->actingAsJwt($this->eu)->getJson("/api/v1/habits/{$alheio->id}/checkins")->assertForbidden();
        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/habits/{$alheio->id}/checkins", ['version' => 'std'])
            ->assertForbidden();

        $this->assertDatabaseCount('habit_checkins', 0);
    }

    public function test_nao_vincula_tarefa_a_habito_de_outro_usuario(): void
    {
        $alheio = Habit::factory()->for($this->outro)->create();
        $minhaTarefa = Task::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks', [
                'title' => 'Tarefa',
                'start_date' => '2026-11-09',
                'end_date' => '2026-11-09',
                'habit_id' => $alheio->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['habit_id']);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$minhaTarefa->id}", ['habit_id' => $alheio->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['habit_id']);

        $this->assertNull($minhaTarefa->fresh()->habit_id);
    }
}
