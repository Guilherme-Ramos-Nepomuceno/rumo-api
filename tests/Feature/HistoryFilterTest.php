<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Busca e filtros do histórico na Agenda (PRD-002, seção 6): valem na página e nos totais. */
class HistoryFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $treino;

    private Category $estudo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->treino = Category::factory()->for($this->user)->create(['label' => 'Treino', 'quadrant' => 'physical']);
        $this->estudo = Category::factory()->for($this->user)->create(['label' => 'Estudo', 'quadrant' => 'mental']);

        $done = ['status' => 'completed', 'completed_at' => now(), 'elapsed_time' => 600];
        Task::factory()->for($this->user)->create($done + ['title' => 'Corrida no parque', 'category_id' => $this->treino->id]);
        Task::factory()->for($this->user)->create($done + ['title' => 'Ler capítulo 3', 'description' => 'livro de corrida', 'category_id' => $this->estudo->id]);
        Task::factory()->for($this->user)->create($done + ['title' => 'Revisar provas', 'category_id' => $this->estudo->id]);
        Task::factory()->for($this->user)->create(['status' => 'pending', 'title' => 'Corrida longa', 'category_id' => $this->treino->id]);
    }

    private function titles(string $query): array
    {
        $response = $this->actingAsJwt($this->user)->getJson("/api/v1/tasks/history?{$query}")->assertOk();

        return collect($response->json('data'))->pluck('title')->sort()->values()->all();
    }

    public function test_busca_no_titulo_e_na_descricao_sem_diferenciar_maiusculas(): void
    {
        $this->assertSame(['Corrida no parque', 'Ler capítulo 3'], $this->titles('q=CORRIDA'));
    }

    public function test_filtra_por_categoria_e_por_area(): void
    {
        $this->assertSame(['Ler capítulo 3', 'Revisar provas'], $this->titles("category_id={$this->estudo->id}"));
        $this->assertSame(['Corrida no parque'], $this->titles('quadrant=physical'));
        $this->assertSame([], $this->titles('quadrant=social'));
    }

    public function test_os_totais_seguem_os_filtros(): void
    {
        $this->actingAsJwt($this->user)
            ->getJson('/api/v1/tasks/history?quadrant=mental&q=revisar')
            ->assertOk()
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.total_time_seconds', 600);
    }

    public function test_area_invalida_e_recusada(): void
    {
        $this->actingAsJwt($this->user)->getJson('/api/v1/tasks/history?quadrant=azul')->assertUnprocessable();
    }
}
