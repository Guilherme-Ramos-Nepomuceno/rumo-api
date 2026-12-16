<?php

namespace Tests\Feature\Authorization;

use App\Access\WorkAccess;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Permissão por membro (ADR-026): quem criou a tarefa e os membros do projeto
 * dela veem e mexem; quem está fora recebe 404 em toda rota que devolve
 * tarefa, etapa ou projeto. Mudar o status e excluir o projeto é dos donos.
 */
class ProjectMemberAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $dona;

    private User $membro;

    private User $deFora;

    private Project $projeto;

    private Task $daDona;

    private Subtask $etapa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dona = User::factory()->create();
        $this->membro = User::factory()->create();
        $this->deFora = User::factory()->create();

        $this->projeto = Project::factory()->for($this->dona)->create(['title' => 'Reforma']);
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->membro->id]);

        $this->daDona = Task::factory()->for($this->dona)->create(['title' => 'Orçar a bancada', 'project_id' => $this->projeto->id]);
        $this->etapa = Subtask::factory()->for($this->daDona)->create();
    }

    public function test_quem_cria_o_projeto_vira_dono(): void
    {
        $this->assertSame(ProjectMember::OWNER, $this->projeto->members()->where('user_id', $this->dona->id)->value('role'));
        $this->assertTrue(WorkAccess::ownsProject($this->dona, $this->projeto));
        $this->assertFalse(WorkAccess::ownsProject($this->membro, $this->projeto));
    }

    public function test_membro_ve_o_projeto_e_as_tarefas_dos_outros(): void
    {
        $this->actingAsJwt($this->membro)->getJson('/api/v1/projects')->assertOk()->assertJsonPath('data.0.id', $this->projeto->id);
        $this->actingAsJwt($this->membro)
            ->getJson("/api/v1/projects/{$this->projeto->id}")
            ->assertOk()
            ->assertJsonPath('data.tasks.0.id', $this->daDona->id);
        $this->actingAsJwt($this->membro)->getJson("/api/v1/tasks/{$this->daDona->id}")->assertOk();
    }

    public function test_membro_edita_conclui_e_avanca_etapa_da_tarefa_de_outra_pessoa(): void
    {
        $this->actingAsJwt($this->membro)->putJson("/api/v1/tasks/{$this->daDona->id}", ['title' => 'Orçar a pia'])->assertOk();
        $this->actingAsJwt($this->membro)->patchJson("/api/v1/subtasks/{$this->etapa->id}/tick")->assertOk();
        $this->actingAsJwt($this->membro)->postJson("/api/v1/tasks/{$this->daDona->id}/complete")->assertOk();

        $this->assertSame('Orçar a pia', $this->daDona->fresh()->title);
        $this->assertSame('completed', $this->daDona->fresh()->status);
    }

    public function test_membro_poe_tarefa_no_projeto_e_edita_o_projeto(): void
    {
        $this->actingAsJwt($this->membro)->postJson('/api/v1/tasks', [
            'title' => 'Medir a pia',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-08',
            'project_id' => $this->projeto->id,
        ])->assertCreated()->assertJsonPath('data.project_id', $this->projeto->id);

        $this->actingAsJwt($this->membro)
            ->putJson("/api/v1/projects/{$this->projeto->id}", ['title' => 'Reforma da cozinha'])
            ->assertOk();
    }

    public function test_so_o_dono_muda_o_status_e_exclui_o_projeto(): void
    {
        $this->actingAsJwt($this->membro)->putJson("/api/v1/projects/{$this->projeto->id}", ['status' => 'archived'])->assertForbidden();
        $this->actingAsJwt($this->membro)->deleteJson("/api/v1/projects/{$this->projeto->id}")->assertForbidden();
        $this->assertSame('active', $this->projeto->fresh()->status);

        $this->actingAsJwt($this->dona)->putJson("/api/v1/projects/{$this->projeto->id}", ['status' => 'archived'])->assertOk();
        $this->actingAsJwt($this->dona)->deleteJson("/api/v1/projects/{$this->projeto->id}")->assertNoContent();
    }

    public function test_excluir_tarefa_e_de_quem_criou_ou_do_dono_do_projeto(): void
    {
        $doMembro = Task::factory()->for($this->membro)->create(['project_id' => $this->projeto->id]);

        $this->actingAsJwt($this->membro)->deleteJson("/api/v1/tasks/{$this->daDona->id}")->assertForbidden();
        $this->assertModelExists($this->daDona);

        $this->actingAsJwt($this->dona)->deleteJson("/api/v1/tasks/{$doMembro->id}")->assertNoContent();
        $this->assertModelMissing($doMembro);
    }

    public function test_membro_nao_tira_do_projeto_a_tarefa_de_outra_pessoa(): void
    {
        // Antes: o membro levava a tarefa para um projeto seu, virava dono dela lá e a excluía
        $dele = $this->actingAsJwt($this->membro)->postJson('/api/v1/projects', ['title' => 'Meu canto'])
            ->assertCreated()->json('data.id');

        $this->actingAsJwt($this->membro)->putJson("/api/v1/tasks/{$this->daDona->id}", ['project_id' => $dele])->assertForbidden();
        $this->actingAsJwt($this->membro)->putJson("/api/v1/tasks/{$this->daDona->id}", ['project_id' => null])->assertForbidden();
        $this->actingAsJwt($this->membro)->deleteJson("/api/v1/tasks/{$this->daDona->id}")->assertForbidden();
        $this->assertSame($this->projeto->id, $this->daDona->fresh()->project_id);

        // Editar sem mexer no projeto continua livre, mandando o mesmo projeto ou nenhum
        $this->actingAsJwt($this->membro)
            ->putJson("/api/v1/tasks/{$this->daDona->id}", ['title' => 'Orçar a pia', 'project_id' => $this->projeto->id])
            ->assertOk();

        // Quem criou tira a própria tarefa; o dono tira a de qualquer pessoa
        $doMembro = Task::factory()->for($this->membro)->create(['project_id' => $this->projeto->id]);
        $this->actingAsJwt($this->membro)->putJson("/api/v1/tasks/{$doMembro->id}", ['project_id' => $dele])->assertOk();
        $this->actingAsJwt($this->dona)->putJson("/api/v1/tasks/{$this->daDona->id}", ['project_id' => null])->assertOk();
        $this->assertNull($this->daDona->fresh()->project_id);
    }

    public function test_quem_esta_fora_recebe_404_em_toda_rota_de_tarefa_etapa_e_projeto(): void
    {
        $as = $this->actingAsJwt($this->deFora);
        $task = $this->daDona->id;
        $project = $this->projeto->id;

        $as->getJson("/api/v1/tasks/{$task}")->assertNotFound();
        $as->putJson("/api/v1/tasks/{$task}", ['title' => 'Invadido'])->assertNotFound();
        $as->postJson("/api/v1/tasks/{$task}/complete")->assertNotFound();
        $as->deleteJson("/api/v1/tasks/{$task}")->assertNotFound();
        $as->patchJson("/api/v1/subtasks/{$this->etapa->id}/tick")->assertNotFound();
        $as->getJson("/api/v1/projects/{$project}")->assertNotFound();
        $as->putJson("/api/v1/projects/{$project}", ['title' => 'Invadido'])->assertNotFound();
        $as->putJson("/api/v1/projects/{$project}", ['status' => 'archived'])->assertNotFound();
        $as->deleteJson("/api/v1/projects/{$project}")->assertNotFound();

        // Nem aparece nas listas, nem aceita pôr tarefa no projeto
        $as->getJson('/api/v1/projects')->assertOk()->assertJsonCount(0, 'data');
        $as->getJson('/api/v1/tasks')->assertOk()->assertJsonCount(0, 'data');
        $as->postJson('/api/v1/tasks', [
            'title' => 'Entrar de lado',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-08',
            'project_id' => $project,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $fresh = $this->daDona->fresh();
        $this->assertSame('Orçar a bancada', $fresh->title);
        $this->assertSame('pending', $fresh->status);
        $this->assertFalse($this->etapa->fresh()->completed);
        $this->assertSame('Reforma', $this->projeto->fresh()->title);
    }

    public function test_quem_sai_do_projeto_perde_o_acesso_na_hora(): void
    {
        ProjectMember::where('user_id', $this->membro->id)->delete();

        $this->actingAsJwt($this->membro)->getJson("/api/v1/tasks/{$this->daDona->id}")->assertNotFound();
        $this->actingAsJwt($this->membro)->getJson("/api/v1/projects/{$this->projeto->id}")->assertNotFound();
    }

    public function test_tarefa_sem_projeto_continua_so_de_quem_criou(): void
    {
        $pessoal = Task::factory()->for($this->dona)->create(['project_id' => null]);

        $this->actingAsJwt($this->membro)->getJson("/api/v1/tasks/{$pessoal->id}")->assertNotFound();
        $this->assertFalse(WorkAccess::tasks($this->membro)->whereKey($pessoal->id)->exists());
        $this->assertTrue(WorkAccess::tasks($this->membro)->whereKey($this->daDona->id)->exists());
    }
}
