<?php

namespace Tests\Feature\Authorization;

use App\Models\Category;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

/**
 * Garante, pelas rotas reais (/api/v1) e pelo JWT real, que um usuário não
 * consegue ver, listar, editar ou excluir tarefas de outro usuário.
 */
class TaskAuthorizationTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    private User $eu;

    private User $outro;

    private Task $minha;

    private Task $alheia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
        $this->outro = User::factory()->create();
        $this->minha = Task::factory()->for($this->eu)->create(['title' => 'Minha tarefa']);
        $this->alheia = Task::factory()->for($this->outro)->create(['title' => 'Tarefa do outro', 'order' => 7]);
    }

    // ---------------------------------------------------------------------
    // Autenticação
    // ---------------------------------------------------------------------

    public function test_sem_token_retorna_401(): void
    {
        $this->getJson('/api/v1/tasks')->assertUnauthorized();
        $this->getJson("/api/v1/tasks/{$this->minha->id}")->assertUnauthorized();
    }

    public function test_token_invalido_retorna_401(): void
    {
        $this->withToken('token-invalido')->getJson('/api/v1/tasks')->assertUnauthorized();
    }

    public function test_token_de_usuario_inexistente_retorna_401(): void
    {
        $token = app(\App\Services\JwtService::class)->encode('00000000-0000-4000-8000-000000000000');

        $this->withToken($token)->getJson('/api/v1/tasks')->assertUnauthorized();
    }

    public function test_token_via_cookie_tambem_autentica(): void
    {
        $token = app(\App\Services\JwtService::class)->encode($this->eu->id);

        $this->withCredentials()
            ->withUnencryptedCookie('token', $token)
            ->getJson('/api/v1/tasks')
            ->assertOk();
    }

    // ---------------------------------------------------------------------
    // Listar
    // ---------------------------------------------------------------------

    public function test_listagem_traz_apenas_as_tarefas_do_usuario(): void
    {
        $response = $this->actingAsJwt($this->eu)->getJson('/api/v1/tasks')->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($this->minha->id));
        $this->assertFalse($ids->contains($this->alheia->id));
    }

    public function test_historico_traz_apenas_concluidas_do_usuario(): void
    {
        $minhaConcluida = Task::factory()->for($this->eu)->completed()->create();
        $alheiaConcluida = Task::factory()->for($this->outro)->completed()->create();

        $response = $this->actingAsJwt($this->eu)->getJson('/api/v1/tasks/history')->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($minhaConcluida->id));
        $this->assertFalse($ids->contains($alheiaConcluida->id));
    }

    // ---------------------------------------------------------------------
    // Ver
    // ---------------------------------------------------------------------

    public function test_dono_ve_a_propria_tarefa(): void
    {
        $this->actingAsJwt($this->eu)
            ->getJson("/api/v1/tasks/{$this->minha->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $this->minha->id);
    }

    public function test_nao_ve_tarefa_de_outro_usuario(): void
    {
        $this->actingAsJwt($this->eu)
            ->getJson("/api/v1/tasks/{$this->alheia->id}")
            ->assertForbidden();
    }

    // ---------------------------------------------------------------------
    // Editar
    // ---------------------------------------------------------------------

    public function test_dono_edita_a_propria_tarefa(): void
    {
        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$this->minha->id}", ['title' => 'Novo título'])
            ->assertOk();

        $this->assertSame('Novo título', $this->minha->fresh()->title);
    }

    public function test_nao_edita_tarefa_de_outro_usuario(): void
    {
        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$this->alheia->id}", ['title' => 'Invadido', 'status' => 'completed'])
            ->assertForbidden();

        $alheia = $this->alheia->fresh();
        $this->assertSame('Tarefa do outro', $alheia->title);
        $this->assertSame('pending', $alheia->status);
    }

    public function test_nao_conclui_tarefa_de_outro_usuario(): void
    {
        $this->actingAsJwt($this->eu)
            ->postJson("/api/v1/tasks/{$this->alheia->id}/complete", [
                'actual_difficulty' => 'easy',
                'actual_satisfaction' => 5,
            ])
            ->assertForbidden();

        $this->assertSame('pending', $this->alheia->fresh()->status);
    }

    public function test_nao_marca_subtask_de_tarefa_de_outro_usuario(): void
    {
        $subtask = Subtask::factory()->for($this->alheia)->create();

        $this->actingAsJwt($this->eu)
            ->patchJson("/api/v1/subtasks/{$subtask->id}/tick", ['elapsed_time_increment' => 10])
            ->assertForbidden();

        $this->assertFalse($subtask->fresh()->completed);
        $this->assertSame(0, $subtask->fresh()->elapsed_time);
    }

    public function test_nao_reordena_tarefa_de_outro_usuario(): void
    {
        $response = $this->actingAsJwt($this->eu)->patchJson('/api/v1/tasks/reorder', [
            'items' => [
                ['id' => $this->alheia->id, 'order' => 99, 'status' => 'paused'],
            ],
        ]);

        $alheia = $this->alheia->fresh();

        $response->assertUnprocessable()->assertJsonValidationErrors('items.0.id');
        $this->assertSame(7, $alheia->order);
        $this->assertSame('pending', $alheia->status);
    }

    public function test_dono_reordena_as_proprias_tarefas(): void
    {
        $this->actingAsJwt($this->eu)->patchJson('/api/v1/tasks/reorder', [
            'items' => [
                ['id' => $this->minha->id, 'order' => 3, 'status' => 'in-progress'],
            ],
        ])->assertOk();

        $minha = $this->minha->fresh();
        $this->assertSame(3, $minha->order);
        $this->assertSame('in-progress', $minha->status);
    }

    public function test_reordenar_com_status_invalido_e_rejeitado(): void
    {
        $this->actingAsJwt($this->eu)->patchJson('/api/v1/tasks/reorder', [
            'items' => [
                ['id' => $this->minha->id, 'order' => 3, 'status' => 'arquivada'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.status');

        $this->assertSame('pending', $this->minha->fresh()->status);
    }

    public function test_nao_associa_categoria_de_outro_usuario_ao_criar_tarefa(): void
    {
        $categoriaAlheia = Category::factory()->for($this->outro)->create();

        $response = $this->actingAsJwt($this->eu)->postJson('/api/v1/tasks', [
            'title' => 'Nova',
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-02',
            'category_id' => $categoriaAlheia->id,
        ])->assertCreated();

        $this->assertNull(Task::find($response->json('data.id'))->category_id);
    }

    // ---------------------------------------------------------------------
    // Excluir
    // ---------------------------------------------------------------------

    public function test_dono_exclui_a_propria_tarefa(): void
    {
        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/tasks/{$this->minha->id}")
            ->assertNoContent();

        $this->assertModelMissing($this->minha);
    }

    public function test_nao_exclui_tarefa_de_outro_usuario(): void
    {
        $this->actingAsJwt($this->eu)
            ->deleteJson("/api/v1/tasks/{$this->alheia->id}")
            ->assertForbidden();

        $this->assertModelExists($this->alheia);
    }

    public function test_limpar_tarefas_remove_apenas_as_do_usuario(): void
    {
        $this->actingAsJwt($this->eu)->deleteJson('/api/v1/tasks')->assertOk();

        $this->assertModelMissing($this->minha);
        $this->assertModelExists($this->alheia);
    }

    // ---------------------------------------------------------------------
    // Sincronização offline (/sync) não pode tocar em tarefas alheias
    // ---------------------------------------------------------------------

    public function test_sync_update_task_com_id_alheio_nao_altera_a_tarefa_do_outro(): void
    {
        $this->actingAsJwt($this->eu)->postJson('/api/v1/sync', [
            ['action' => 'update_task', 'payload' => [
                'id' => $this->alheia->id,
                'title' => 'Invadido',
                'start_date' => '2026-01-01',
                'end_date' => '2026-01-02',
            ]],
        ])->assertOk();

        $this->assertSame('Tarefa do outro', $this->alheia->fresh()->title);
        $this->assertSame($this->outro->id, $this->alheia->fresh()->user_id);
    }

    public function test_sync_delete_e_complete_com_id_alheio_sao_ignorados(): void
    {
        $subtask = Subtask::factory()->for($this->alheia)->create();

        $this->actingAsJwt($this->eu)->postJson('/api/v1/sync', [
            ['action' => 'complete_task', 'payload' => ['id' => $this->alheia->id]],
            ['action' => 'subtask_tick', 'payload' => ['id' => $subtask->id]],
            ['action' => 'delete_task', 'payload' => ['id' => $this->alheia->id]],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'ignored')
            ->assertJsonPath('results.1.status', 'ignored');

        $this->assertModelExists($this->alheia);
        $this->assertSame('pending', $this->alheia->fresh()->status);
        $this->assertFalse($subtask->fresh()->completed);
    }
}
