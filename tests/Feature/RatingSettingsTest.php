<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Avaliação ao concluir: só o interruptor da dificuldade (PRD-002 fase 2; PRD-004 fase 1; ADR-019). */
class RatingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_comeca_com_a_dificuldade_ligada_e_sem_satisfacao(): void
    {
        $eu = User::factory()->create();

        $this->actingAsJwt($eu)
            ->getJson('/api/v1/settings/rating')
            ->assertOk()
            ->assertExactJson(['rate_difficulty' => true]);
    }

    public function test_liga_e_desliga_a_dificuldade(): void
    {
        $eu = User::factory()->create();

        $this->actingAsJwt($eu)
            ->putJson('/api/v1/settings/rating', ['rate_difficulty' => false])
            ->assertOk()
            ->assertExactJson(['rate_difficulty' => false]);

        $this->actingAsJwt($eu)->getJson('/api/v1/settings/rating')->assertExactJson(['rate_difficulty' => false]);
    }

    /** ADR-019: o interruptor da satisfação saiu; sozinho, não é aceito. */
    public function test_interruptor_de_satisfacao_nao_existe_mais(): void
    {
        $eu = User::factory()->create();

        $this->actingAsJwt($eu)
            ->putJson('/api/v1/settings/rating', ['rate_satisfaction' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate_difficulty']);
    }

    public function test_preferencia_a_cada_3_e_memoria_nao_existem_mais(): void
    {
        $eu = User::factory()->create();

        $this->actingAsJwt($eu)->putJson('/api/v1/settings/rating', ['preference' => 'sometimes'])->assertUnprocessable();
        $this->actingAsJwt($eu)->getJson('/api/v1/rating-memory?key=task:others:x')->assertNotFound();
    }
}
