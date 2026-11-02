<?php

namespace Tests\Feature\Authorization;

use App\Models\Category;
use App\Models\Objective;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ObjectiveAuthorizationTest extends TestCase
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

    public function test_listagem_traz_apenas_objetivos_do_usuario(): void
    {
        $meu = Objective::factory()->for($this->eu)->create();
        $alheio = Objective::factory()->for($this->outro)->create();

        $ids = collect($this->actingAsJwt($this->eu)->getJson('/api/v1/objectives')->assertOk()->json())
            ->pluck('id');

        $this->assertTrue($ids->contains($meu->id));
        $this->assertFalse($ids->contains($alheio->id));
    }

    public function test_nao_edita_nem_exclui_objetivo_de_outro_usuario(): void
    {
        $alheio = Objective::factory()->for($this->outro)->create(['title' => 'Original']);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/objectives/{$alheio->id}", ['title' => 'Invadido'])
            ->assertForbidden();
        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/objectives/{$alheio->id}")
            ->assertForbidden();

        $this->assertSame('Original', $alheio->fresh()->title);
    }

    public function test_nao_vincula_tarefa_de_outro_usuario_ao_proprio_objetivo(): void
    {
        $meu = Objective::factory()->for($this->eu)->create();
        $tarefaAlheia = Task::factory()->for($this->outro)->create();

        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/objectives/{$meu->id}/tasks/{$tarefaAlheia->id}")
            ->assertForbidden();

        $this->assertCount(0, $meu->tasks()->get());
    }

    public function test_nao_mexe_nas_tarefas_de_objetivo_de_outro_usuario(): void
    {
        $alheio = Objective::factory()->for($this->outro)->create();
        $tarefaAlheia = Task::factory()->for($this->outro)->create();
        $alheio->tasks()->attach($tarefaAlheia->id);

        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/objectives/{$alheio->id}/tasks/{$tarefaAlheia->id}")
            ->assertForbidden();

        $this->assertCount(1, $alheio->tasks()->get());
    }

    public function test_nao_vincula_categoria_de_outro_usuario_ao_objetivo(): void
    {
        $categoriaAlheia = Category::factory()->for($this->outro)->create(['label' => 'Segredo do outro']);
        $meu = Objective::factory()->for($this->eu)->create();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/objectives', ['title' => 'Novo', 'category_id' => $categoriaAlheia->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category_id');
        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/objectives/{$meu->id}", ['category_id' => $categoriaAlheia->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category_id');

        $this->assertNull($meu->fresh()->category_id);
    }

    public function test_vincula_categoria_propria_ou_do_sistema_ao_objetivo(): void
    {
        $minha = Category::factory()->for($this->eu)->create();
        $sistema = Category::factory()->system()->create();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/objectives', ['title' => 'Com a minha', 'category_id' => $minha->id])
            ->assertCreated()
            ->assertJsonPath('category.id', $minha->id);
        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/objectives', ['title' => 'Com a do sistema', 'category_id' => $sistema->id])
            ->assertCreated()
            ->assertJsonPath('category.id', $sistema->id);
    }
}
