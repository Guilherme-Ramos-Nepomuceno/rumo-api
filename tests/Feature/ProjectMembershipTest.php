<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ShareLink;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Papéis, sair e remover (ADR-026). O projeto nunca fica sem dono; quem sai
 * deixa no projeto as tarefas que criou e para de vê-las; o histórico da
 * conversa só abre. Excluir a conta com projeto em grupo pede passar a posse.
 */
class ProjectMembershipTest extends TestCase
{
    use RefreshDatabase;

    private const SENHA = 'SenhaForte#2026';

    private User $dona;

    private User $membro;

    private Project $projeto;

    private ProjectMember $doMembro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dona = User::factory()->create(['name' => 'Ana', 'password' => self::SENHA]);
        $this->membro = User::factory()->create(['name' => 'Bruno', 'password' => self::SENHA]);
        $this->projeto = Project::factory()->for($this->dona)->create(['title' => 'Reforma']);
        $this->doMembro = ProjectMember::create([
            'project_id' => $this->projeto->id,
            'user_id' => $this->membro->id,
            'sees_messages_since' => now(),
        ]);
    }

    private function url(ProjectMember $member): string
    {
        return "/api/v1/projects/{$this->projeto->id}/members/{$member->id}";
    }

    private function daDona(): ProjectMember
    {
        return $this->projeto->members()->where('user_id', $this->dona->id)->sole();
    }

    public function test_dono_muda_o_papel_e_o_projeto_nunca_fica_sem_dono(): void
    {
        $this->actingAsJwt($this->dona)
            ->patchJson($this->url($this->daDona()), ['role' => 'member'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->actingAsJwt($this->dona)->patchJson($this->url($this->doMembro), ['role' => 'owner'])->assertNoContent();
        $this->actingAsJwt($this->dona)->patchJson($this->url($this->daDona()), ['role' => 'member'])->assertNoContent();

        $this->assertSame('owner', $this->doMembro->fresh()->role);
        $this->assertSame('member', $this->daDona()->role);
    }

    public function test_membro_nao_muda_papel_nem_remove(): void
    {
        $this->actingAsJwt($this->membro)->patchJson($this->url($this->doMembro), ['role' => 'owner'])->assertForbidden();
        $this->actingAsJwt($this->membro)->deleteJson($this->url($this->daDona()))->assertForbidden();

        $this->assertSame('member', $this->doMembro->fresh()->role);
    }

    public function test_historico_so_abre(): void
    {
        $this->actingAsJwt($this->dona)
            ->patchJson($this->url($this->doMembro), ['full_history' => false])
            ->assertUnprocessable();
        $this->assertNotNull($this->doMembro->fresh()->sees_messages_since);

        $this->actingAsJwt($this->dona)->patchJson($this->url($this->doMembro), ['full_history' => true])->assertNoContent();
        $this->assertNull($this->doMembro->fresh()->sees_messages_since);
    }

    public function test_quem_sai_deixa_as_tarefas_no_projeto_e_para_de_ve_las(): void
    {
        $tarefa = Task::factory()->for($this->membro)->create(['project_id' => $this->projeto->id, 'status' => 'todo']);
        $pessoal = Task::factory()->for($this->membro)->create(['project_id' => null, 'status' => 'todo']);

        $this->actingAsJwt($this->membro)->deleteJson($this->url($this->doMembro))->assertNoContent();

        $this->assertFalse($this->projeto->members()->where('user_id', $this->membro->id)->exists());
        $this->assertSame($this->projeto->id, $tarefa->fresh()->project_id);

        $this->actingAsJwt($this->membro)->getJson("/api/v1/projects/{$this->projeto->id}")->assertNotFound();
        $this->actingAsJwt($this->membro)->getJson("/api/v1/tasks/{$tarefa->id}")->assertNotFound();
        $this->actingAsJwt($this->membro)->putJson("/api/v1/tasks/{$tarefa->id}", ['project_id' => null])->assertNotFound();
        $kanban = $this->actingAsJwt($this->membro)->getJson('/api/v1/tasks')->assertOk()->json('data.*.id');
        $this->assertSame([$pessoal->id], $kanban);

        // A dona continua vendo a tarefa no projeto
        $this->actingAsJwt($this->dona)->getJson("/api/v1/tasks/{$tarefa->id}")->assertOk();
    }

    public function test_quem_sai_perde_o_link_publico_e_a_exportacao_das_tarefas_do_projeto(): void
    {
        $tarefa = Task::factory()->for($this->membro)->create(['project_id' => $this->projeto->id, 'title' => 'Orçar a bancada']);
        $pessoal = Task::factory()->for($this->membro)->create(['project_id' => null]);
        $dele = Project::factory()->for($this->membro)->create(['title' => 'Mudança']);
        $link = fn (Task $t) => ['kind' => 'task', 'target_id' => $t->id, 'includes' => ['time', 'comments']];

        $token = $this->actingAsJwt($this->membro)->postJson('/api/v1/share-links', $link($tarefa))
            ->assertCreated()->json('link.token');
        $this->withoutToken()->getJson("/api/v1/public/shares/{$token}")->assertOk();

        $this->actingAsJwt($this->dona)->deleteJson($this->url($this->doMembro))->assertNoContent();

        // O link antigo cai, e não dá para fazer outro
        $this->assertSame(0, ShareLink::where('token', $token)->count());
        $this->withoutToken()->getJson("/api/v1/public/shares/{$token}")->assertNotFound();
        $this->actingAsJwt($this->membro)->postJson('/api/v1/share-links', $link($tarefa))->assertNotFound();
        $this->actingAsJwt($this->membro)->postJson('/api/v1/share-links', $link($pessoal))->assertCreated();

        $export = $this->actingAsJwt($this->membro)->getJson('/api/v1/account/export')->assertOk();
        $this->assertSame([$pessoal->id], $export->json('tasks.*.id'));
        $this->assertSame([$dele->id], $export->json('projects.*.id'));
    }

    public function test_link_publico_cai_quando_quem_compartilhou_perde_a_tarefa(): void
    {
        // Mesmo sem passar pela saída (link de antes desta regra), a página confere quem vê
        $tarefa = Task::factory()->for($this->membro)->create(['project_id' => $this->projeto->id]);
        $link = ShareLink::create([
            'user_id' => $this->membro->id,
            'token' => ShareLink::newToken(),
            'kind' => 'task',
            'target_id' => $tarefa->id,
            'includes' => [],
            'timezone' => 'America/Sao_Paulo',
        ]);
        $this->withoutToken()->getJson("/api/v1/public/shares/{$link->token}")->assertOk();

        $this->doMembro->delete();

        $this->withoutToken()->getJson("/api/v1/public/shares/{$link->token}")->assertNotFound();
    }

    public function test_o_ultimo_dono_nao_sai_e_quem_esta_sozinho_exclui_em_vez_de_sair(): void
    {
        $this->actingAsJwt($this->dona)
            ->deleteJson($this->url($this->daDona()))
            ->assertUnprocessable()
            ->assertJsonPath('errors.member.0', 'Você é o único dono. Faça outra pessoa dona antes de sair.');

        $sozinho = Project::factory()->for($this->dona)->create();
        $minha = $sozinho->members()->sole();
        $this->actingAsJwt($this->dona)
            ->deleteJson("/api/v1/projects/{$sozinho->id}/members/{$minha->id}")
            ->assertUnprocessable()
            ->assertJsonPath('errors.member.0', 'Você é a única pessoa no projeto. Para sair, exclua o projeto.');
    }

    public function test_dono_remove_e_a_pessoa_recebe_aviso(): void
    {
        $this->actingAsJwt($this->dona)->deleteJson($this->url($this->doMembro))->assertNoContent();

        $this->assertFalse($this->projeto->members()->where('user_id', $this->membro->id)->exists());
        $aviso = Notice::where('user_id', $this->membro->id)->sole();
        $this->assertSame('membro_removido', $aviso->kind);
        $this->assertSame('Ana tirou você do projeto Reforma.', $aviso->text);
    }

    public function test_excluir_a_conta_sendo_a_unica_dona_pede_passar_a_posse(): void
    {
        $this->actingAsJwt($this->dona)
            ->deleteJson('/api/v1/account', ['password' => self::SENHA])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'Passe a posse antes de excluir a conta. Você é a única dona ou dono de: Reforma.');

        $this->assertModelExists($this->dona);
    }

    public function test_excluir_a_conta_deixa_o_projeto_em_grupo_com_quem_fica(): void
    {
        $tarefa = Task::factory()->for($this->dona)->create(['project_id' => $this->projeto->id]);
        $sozinho = Project::factory()->for($this->dona)->create();
        $this->doMembro->update(['role' => 'owner']);

        $this->actingAsJwt($this->dona)->deleteJson('/api/v1/account', ['password' => self::SENHA])->assertNoContent();

        $this->assertModelMissing($this->dona);
        $this->assertModelMissing($sozinho);
        $this->assertSame($this->membro->id, $this->projeto->fresh()->user_id);
        $this->assertSame($this->membro->id, $tarefa->fresh()->user_id);
        $this->assertSame(1, $this->projeto->members()->count());
    }

    public function test_quem_saiu_e_depois_exclui_a_conta_nao_leva_o_projeto_que_criou(): void
    {
        $this->doMembro->update(['role' => 'owner']);
        $this->actingAsJwt($this->dona)->deleteJson($this->url($this->daDona()))->assertNoContent();

        $this->actingAsJwt($this->dona)->deleteJson('/api/v1/account', ['password' => self::SENHA])->assertNoContent();

        $this->assertModelExists($this->projeto);
        $this->assertSame($this->membro->id, $this->projeto->fresh()->user_id);
    }
}
