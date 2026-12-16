<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryQuadrantTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eu = User::factory()->create();
    }

    public function test_palpite_pelo_nome_sem_acento_e_pelo_icone(): void
    {
        $this->assertSame('physical', Category::guessQuadrant('Saúde'));
        $this->assertSame('physical', Category::guessQuadrant('Água'));
        $this->assertSame('recovery', Category::guessQuadrant('Meditação'));
        $this->assertSame('social', Category::guessQuadrant('Família'));
        $this->assertSame('mental', Category::guessQuadrant('Trabalho'));
        $this->assertSame('physical', Category::guessQuadrant('Rotina', 'dumbbell'));
        $this->assertSame('recovery', Category::guessQuadrant('Rotina', 'gamepad-2'));
        $this->assertSame('mental', Category::guessQuadrant('Qualquer coisa', 'tag'));
    }

    public function test_criar_sem_quadrante_usa_o_palpite(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/categories', ['label' => 'Treino', 'icon' => 'Dumbbell'])
            ->assertCreated()
            ->assertJsonPath('data.quadrant', 'physical')
            ->assertJsonPath('data.is_recovery', false);
    }

    public function test_criar_com_quadrante_escolhido(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/categories', ['label' => 'Treino', 'quadrant' => 'social'])
            ->assertCreated()
            ->assertJsonPath('data.quadrant', 'social');
    }

    public function test_quadrante_invalido_e_recusado(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/categories', ['label' => 'Treino', 'quadrant' => 'espiritual'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quadrant');
    }

    public function test_recuperacao_e_is_recovery_andam_juntos(): void
    {
        $categoria = Category::factory()->for($this->eu)->create(['label' => 'Leitura', 'quadrant' => 'mental']);
        $this->assertFalse($categoria->is_recovery);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/categories/{$categoria->id}", ['label' => 'Leitura', 'quadrant' => 'recovery'])
            ->assertOk()
            ->assertJsonPath('data.is_recovery', true);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/categories/{$categoria->id}", ['label' => 'Leitura', 'quadrant' => 'mental'])
            ->assertOk()
            ->assertJsonPath('data.is_recovery', false);
    }

    public function test_front_antigo_marcando_is_recovery_vira_recuperacao(): void
    {
        $categoria = Category::factory()->for($this->eu)->create(['label' => 'Leitura']);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/categories/{$categoria->id}", ['label' => 'Leitura', 'is_recovery' => true])
            ->assertOk()
            ->assertJsonPath('data.quadrant', 'recovery');
    }

    public function test_renomear_mantem_o_quadrante_escolhido(): void
    {
        $categoria = Category::factory()->for($this->eu)->create(['label' => 'Leitura', 'quadrant' => 'social']);

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/categories/{$categoria->id}", ['label' => 'Treino'])
            ->assertOk()
            ->assertJsonPath('data.quadrant', 'social');
    }
}
