<?php

namespace Tests\Feature;

use App\Email\EmailGateway;
use App\Email\RecordingEmailGateway;
use App\Models\Baton;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ProjectInvite;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\TaskDelivery;
use App\Models\User;
use App\Models\WorkSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Enviar uma tarefa para alguém (ADR-027): Recebidas no Início, aceitar põe a
 * tarefa no Kanban de quem recebeu, recusar pede um motivo que volta para
 * quem mandou. E-mail de fora do projeto vira convite.
 */
class TaskDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $bruno;

    private User $carla;

    private Project $projeto;

    private Task $tarefa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(EmailGateway::class, new RecordingEmailGateway);
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->carla = User::factory()->create(['name' => 'Carla']);
        $this->projeto = Project::factory()->for($this->ana)->create(['title' => 'Reforma da cozinha']);
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->bruno->id]);
        $this->tarefa = Task::factory()->create([
            'user_id' => $this->ana->id,
            'project_id' => $this->projeto->id,
            'category_id' => null,
            'title' => 'Orçar a bancada',
            'status' => 'pending',
            'completed_at' => null,
        ]);
    }

    private function mandar(User $from, array $body)
    {
        return $this->actingAsJwt($from)->postJson("/api/v1/tasks/{$this->tarefa->id}/deliveries", $body);
    }

    private function recebida(): TaskDelivery
    {
        return TaskDelivery::where('task_id', $this->tarefa->id)->latest()->firstOrFail();
    }

    private function kanbanIds(User $user): array
    {
        return collect($this->actingAsJwt($user)->getJson('/api/v1/tasks')->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_quem_recebe_ve_em_recebidas_com_quem_mandou_e_a_nota(): void
    {
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id, 'note' => 'Até sexta'])->assertCreated();

        $this->actingAsJwt($this->bruno)->getJson('/api/v1/deliveries')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.task.title', 'Orçar a bancada')
            ->assertJsonPath('data.0.project.title', 'Reforma da cozinha')
            ->assertJsonPath('data.0.from', 'Ana')
            ->assertJsonPath('data.0.note', 'Até sexta');

        $aviso = Notice::where('user_id', $this->bruno->id)->sole();
        $this->assertSame('tarefa_recebida', $aviso->kind);
        $this->assertSame('/home', $aviso->link);
    }

    public function test_aceitar_poe_a_tarefa_no_kanban_de_quem_recebeu(): void
    {
        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->ana));
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();

        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$this->recebida()->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.assignee.name', 'Bruno')
            ->assertJsonPath('data.shared', true);

        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->bruno));
        $this->assertNotContains($this->tarefa->id, $this->kanbanIds($this->ana));
        $this->assertSame('tarefa_aceita', Notice::where('user_id', $this->ana->id)->sole()->kind);

        // Quem está com a tarefa reordena o próprio Kanban
        $this->actingAsJwt($this->bruno)->patchJson('/api/v1/tasks/reorder', [
            'items' => [['id' => $this->tarefa->id, 'order' => 4, 'status' => 'pending']],
        ])->assertOk();
        $this->assertSame(4, $this->tarefa->fresh()->order);

        // Responder de novo não vale
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$this->recebida()->id}/accept")->assertStatus(410);
    }

    public function test_recusar_pede_motivo_e_devolve_para_quem_mandou(): void
    {
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $url = "/api/v1/deliveries/{$this->recebida()->id}/decline";

        $this->actingAsJwt($this->bruno)->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actingAsJwt($this->bruno)->postJson($url, ['reason' => 'Sem tempo esta semana'])->assertNoContent();

        $this->assertNull($this->tarefa->fresh()->assignee_id);
        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->ana));
        $aviso = Notice::where('user_id', $this->ana->id)->sole();
        $this->assertSame('tarefa_recusada', $aviso->kind);
        $this->assertSame('Bruno recusou a tarefa Orçar a bancada: Sem tempo esta semana', $aviso->text);
        $this->actingAsJwt($this->ana)->getJson("/api/v1/tasks/{$this->tarefa->id}/work")
            ->assertJsonPath('delivery.status', 'declined')
            ->assertJsonPath('delivery.decline_reason', 'Sem tempo esta semana');
    }

    public function test_mandar_de_novo_cancela_a_anterior(): void
    {
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->carla->id]);
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $primeira = $this->recebida();

        $this->mandar($this->ana, ['to_user_id' => $this->carla->id])->assertCreated();

        $this->assertSame(TaskDelivery::CANCELED, $primeira->fresh()->status);
        $this->actingAsJwt($this->bruno)->getJson('/api/v1/deliveries')->assertJsonCount(0, 'data');
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$primeira->id}/accept")->assertStatus(410);
    }

    public function test_regras_de_quem_manda_e_para_quem(): void
    {
        // Tarefa sem projeto não vai para ninguém
        $pessoal = Task::factory()->create(['user_id' => $this->ana->id, 'project_id' => null, 'category_id' => null]);
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$pessoal->id}/deliveries", ['to_user_id' => $this->bruno->id])
            ->assertUnprocessable()->assertJsonValidationErrors('task');

        // Para quem não está no projeto, por id: recusado
        $this->mandar($this->ana, ['to_user_id' => $this->carla->id])->assertUnprocessable()->assertJsonValidationErrors('to_user_id');
        // Para si mesma: recusado
        $this->mandar($this->ana, ['to_user_id' => $this->ana->id])->assertUnprocessable()->assertJsonValidationErrors('to_user_id');

        // Membro que não criou nem está com a tarefa não manda
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->carla->id]);
        $this->mandar($this->carla, ['to_user_id' => $this->bruno->id])->assertForbidden();
    }

    public function test_quem_esta_fora_recebe_404(): void
    {
        $this->mandar($this->carla, ['to_user_id' => $this->bruno->id])->assertNotFound();

        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $id = $this->recebida()->id;
        // A entrega de outra pessoa não existe para quem não é o destino
        $this->actingAsJwt($this->ana)->postJson("/api/v1/deliveries/{$id}/accept")->assertNotFound();
        $this->actingAsJwt($this->carla)->postJson("/api/v1/deliveries/{$id}/decline", ['reason' => 'x'])->assertNotFound();
    }

    public function test_email_de_fora_vira_convite_e_a_tarefa_espera_a_pessoa_entrar(): void
    {
        $resposta = $this->mandar($this->ana, ['email' => 'Davi@Exemplo.test', 'note' => 'Quando puder'])->assertCreated();
        $this->assertStringContainsString('/convite/', $resposta->json('invite_link'));

        $convite = ProjectInvite::where('email', 'davi@exemplo.test')->sole();
        $this->assertSame('member', $convite->role);

        $davi = User::factory()->create(['name' => 'Davi', 'email' => 'davi@exemplo.test', 'email_verified_at' => now()]);
        $this->actingAsJwt($davi)->postJson("/api/v1/invites/{$convite->id}/accept")->assertOk();

        $this->actingAsJwt($davi)->getJson('/api/v1/deliveries')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.note', 'Quando puder');
    }

    public function test_email_de_quem_ja_esta_no_projeto_vai_direto(): void
    {
        $this->mandar($this->ana, ['email' => $this->bruno->email])->assertCreated()->assertJsonPath('invite_link', null);

        $this->assertSame($this->bruno->id, $this->recebida()->to_user_id);
        $this->assertSame(0, ProjectInvite::count());
    }

    public function test_quem_sai_do_projeto_devolve_a_tarefa_para_quem_criou(): void
    {
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$this->recebida()->id}/accept")->assertOk();

        $membro = ProjectMember::where('user_id', $this->bruno->id)->sole();
        $this->actingAsJwt($this->bruno)->deleteJson("/api/v1/projects/{$this->projeto->id}/members/{$membro->id}")->assertNoContent();

        $this->assertNull($this->tarefa->fresh()->assignee_id);
        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->ana));
    }

    public function test_limpar_as_tarefas_devolve_a_recebida_em_vez_de_apagar(): void
    {
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$this->recebida()->id}/accept")->assertOk();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/play")->assertOk();
        $propria = Task::factory()->create(['user_id' => $this->bruno->id, 'project_id' => $this->projeto->id]);

        $this->actingAsJwt($this->bruno)->deleteJson('/api/v1/tasks')->assertOk();

        $this->assertModelMissing($propria);
        $this->assertModelExists($this->tarefa);
        $this->assertNull($this->tarefa->fresh()->assignee_id);
        $this->assertNull($this->tarefa->fresh()->active_started_at);
        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->ana));
        $this->assertSame([], $this->kanbanIds($this->bruno));
    }

    public function test_tirar_a_tarefa_do_projeto_tira_quem_estava_com_ela(): void
    {
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$this->recebida()->id}/accept")->assertOk();

        $this->actingAsJwt($this->ana)->putJson("/api/v1/tasks/{$this->tarefa->id}", ['project_id' => null])->assertOk();

        $this->assertNull($this->tarefa->fresh()->assignee_id);
        $this->assertNotContains($this->tarefa->id, $this->kanbanIds($this->bruno));
        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->ana));
    }

    /**
     * Excluir o projeto anula o project_id pela chave estrangeira, sem passar
     * pelo Eloquent: a tarefa recebida ficava no Kanban de quem a recebeu (que
     * a lia e mexia) e sumia do de quem a criou, com o bastão ainda preso.
     */
    public function test_excluir_o_projeto_devolve_a_tarefa_para_quem_criou(): void
    {
        $this->mandar($this->ana, ['to_user_id' => $this->bruno->id])->assertCreated();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$this->recebida()->id}/accept")->assertOk();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/play")->assertOk();
        // Pausar guarda o bastão
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/pause")->assertOk();

        $this->actingAsJwt($this->ana)->deleteJson("/api/v1/projects/{$this->projeto->id}")->assertNoContent();

        $tarefa = $this->tarefa->fresh();
        $this->assertNull($tarefa->project_id);
        $this->assertNull($tarefa->assignee_id);
        $this->assertSame([], $this->kanbanIds($this->bruno));
        $this->assertContains($this->tarefa->id, $this->kanbanIds($this->ana));
        $this->actingAsJwt($this->bruno)->getJson("/api/v1/tasks/{$this->tarefa->id}")->assertNotFound();
        $this->assertSame(0, Baton::where('task_id', $this->tarefa->id)->whereNotNull('user_id')->count());
        $this->assertSame(0, WorkSession::where('task_id', $this->tarefa->id)->whereNull('ended_at')->count());
    }
}
