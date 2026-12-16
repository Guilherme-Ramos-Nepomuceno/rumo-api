<?php

namespace Tests\Feature\Authorization;

use App\Models\Category;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Projeto de outra pessoa não existe para quem é de fora: 404 em toda rota (ADR-025). */
class ProjectAuthorizationTest extends TestCase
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

    public function test_listagem_traz_apenas_projetos_do_usuario(): void
    {
        $meu = Project::factory()->for($this->eu)->create();
        $alheio = Project::factory()->for($this->outro)->create();

        $ids = collect($this->actingAsJwt($this->eu)->getJson('/api/v1/projects')->assertOk()->json('data'))
            ->pluck('id');

        $this->assertTrue($ids->contains($meu->id));
        $this->assertFalse($ids->contains($alheio->id));
    }

    public function test_projeto_de_outra_pessoa_responde_404_em_toda_rota(): void
    {
        $alheio = Project::factory()->for($this->outro)->create(['title' => 'Original']);
        Task::factory()->for($this->outro)->create(['title' => 'Tarefa secreta', 'project_id' => $alheio->id]);

        $this->actingAsJwt($this->eu)->getJson("/api/v1/projects/{$alheio->id}")->assertNotFound()
            ->assertDontSee('Tarefa secreta');
        $this->actingAsJwt($this->eu)->putJson("/api/v1/projects/{$alheio->id}", ['title' => 'Invadido'])->assertNotFound();
        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/projects/{$alheio->id}")->assertNotFound();

        $this->assertSame('Original', $alheio->fresh()->title);
    }

    public function test_nao_poe_tarefa_em_projeto_de_outra_pessoa(): void
    {
        $alheio = Project::factory()->for($this->outro)->create();
        $minha = Task::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$minha->id}", ['project_id' => $alheio->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('project_id');
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks', [
                'title' => 'Nova',
                'start_date' => '2026-12-07',
                'end_date' => '2026-12-07',
                'project_id' => $alheio->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('project_id');

        $this->assertNull($minha->fresh()->project_id);
        $this->assertSame(0, $alheio->tasks()->count());
    }

    public function test_nao_vincula_categoria_de_outro_usuario_ao_projeto(): void
    {
        $categoriaAlheia = Category::factory()->for($this->outro)->create(['label' => 'Segredo do outro']);
        $meu = Project::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/projects', ['title' => 'Novo', 'category_id' => $categoriaAlheia->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category_id');
        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/projects/{$meu->id}", ['category_id' => $categoriaAlheia->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category_id');

        $this->assertNull($meu->fresh()->category_id);
    }

    public function test_vincula_categoria_propria_ou_do_sistema_ao_projeto(): void
    {
        $minha = Category::factory()->for($this->eu)->create();
        $sistema = Category::factory()->system()->create();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/projects', ['title' => 'Com a minha', 'category_id' => $minha->id])
            ->assertCreated()
            ->assertJsonPath('data.category.id', $minha->id);
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/projects', ['title' => 'Com a do sistema', 'category_id' => $sistema->id])
            ->assertCreated()
            ->assertJsonPath('data.category.id', $sistema->id);
    }
}
