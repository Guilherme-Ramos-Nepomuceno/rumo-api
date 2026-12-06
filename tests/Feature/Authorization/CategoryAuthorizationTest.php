<?php

namespace Tests\Feature\Authorization;

use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    private User $outro;

    private Category $minha;

    private Category $alheia;

    private Category $sistema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
        $this->outro = User::factory()->create();
        $this->minha = Category::factory()->for($this->eu)->create(['label' => 'Minha']);
        $this->alheia = Category::factory()->for($this->outro)->create(['label' => 'Do outro']);
        $this->sistema = Category::factory()->system()->create(['label' => 'Sistema']);
    }

    public function test_listagem_traz_as_proprias_e_as_do_sistema_mas_nao_as_de_outros(): void
    {
        $ids = collect($this->actingAsJwt($this->eu)->getJson('/api/v1/categories')->assertOk()->json('data'))
            ->pluck('id');

        $this->assertTrue($ids->contains($this->minha->id));
        $this->assertTrue($ids->contains($this->sistema->id));
        $this->assertFalse($ids->contains($this->alheia->id));
    }

    public function test_carga_das_tarefas_traz_as_categorias_do_sistema(): void
    {
        $ids = collect($this->actingAsJwt($this->eu)->getJson('/api/v1/tasks')->assertOk()->json('categories'))
            ->pluck('id');

        $this->assertTrue($ids->contains($this->minha->id));
        $this->assertTrue($ids->contains($this->sistema->id));
        $this->assertFalse($ids->contains($this->alheia->id));
    }

    public function test_dono_edita_a_propria_categoria(): void
    {
        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/categories/{$this->minha->id}", ['label' => 'Renomeada'])
            ->assertOk();

        $this->assertSame('Renomeada', $this->minha->fresh()->label);
    }

    public function test_nao_edita_categoria_de_outro_usuario_nem_do_sistema(): void
    {
        foreach ([$this->alheia, $this->sistema] as $category) {
            $this->actingAsJwt($this->eu)
                ->patchJson("/api/v1/categories/{$category->id}", ['label' => 'Invadida'])
                ->assertForbidden();

            $this->assertNotSame('Invadida', $category->fresh()->label);
        }
    }

    public function test_nao_exclui_categoria_de_outro_usuario_nem_suas_tarefas(): void
    {
        $tarefa = Task::factory()->for($this->outro)->create(['category_id' => $this->alheia->id]);

        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/categories/{$this->alheia->id}")
            ->assertForbidden();

        $this->assertModelExists($this->alheia);
        $this->assertModelExists($tarefa);
    }

    public function test_nao_exclui_categoria_do_sistema(): void
    {
        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/categories/{$this->sistema->id}")
            ->assertForbidden();

        $this->assertModelExists($this->sistema);
    }

    public function test_dono_exclui_a_propria_categoria(): void
    {
        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/categories/{$this->minha->id}")
            ->assertNoContent();

        $this->assertModelMissing($this->minha);
    }

    public function test_excluir_categoria_move_as_tarefas_para_outros(): void
    {
        $outros = Category::factory()->system()->create(['label' => Category::FALLBACK_LABEL]);
        $tarefa = Task::factory()->for($this->eu)->create(['category_id' => $this->minha->id]);

        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/categories/{$this->minha->id}")
            ->assertNoContent();

        $this->assertModelExists($tarefa);
        $this->assertSame($outros->id, $tarefa->fresh()->category_id);
    }

    public function test_sem_outros_as_tarefas_ficam_sem_categoria(): void
    {
        $tarefa = Task::factory()->for($this->eu)->create(['category_id' => $this->minha->id]);

        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/categories/{$this->minha->id}")
            ->assertNoContent();

        $this->assertModelExists($tarefa);
        $this->assertNull($tarefa->fresh()->category_id);
    }
}
