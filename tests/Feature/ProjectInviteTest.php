<?php

namespace Tests\Feature;

use App\Email\EmailGateway;
use App\Email\RecordingEmailGateway;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ProjectInvite;
use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Convites (ADR-026): o convite é preso ao e-mail confirmado, o token só
 * existe em hash, vence em 7 dias e vale uma vez. Antes de aceitar, o link
 * mostra só o nome do projeto, quem convidou e o e-mail com o meio escondido.
 */
class ProjectInviteTest extends TestCase
{
    use RefreshDatabase;

    private RecordingEmailGateway $emails;

    private User $dona;

    private User $membro;

    private Project $projeto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emails = new RecordingEmailGateway;
        $this->app->instance(EmailGateway::class, $this->emails);

        $this->dona = User::factory()->create(['name' => 'Ana']);
        $this->membro = User::factory()->create(['name' => 'Caio']);
        $this->projeto = Project::factory()->for($this->dona)->create(['title' => 'Reforma da cozinha', 'description' => 'segredo do projeto']);
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->membro->id]);
    }

    /** Convida e devolve o token, lido do link do e-mail como a pessoa leria. */
    private function invite(User $by, string $email, array $extra = []): string
    {
        $this->actingAsJwt($by)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => [$email], ...$extra])
            ->assertCreated();

        $sent = $this->emails->sent('convite');
        $link = (string) end($sent)->data['link'];

        return substr($link, strrpos($link, '/') + 1);
    }

    public function test_membro_convida_e_o_link_vai_por_email_com_o_token_so_em_hash(): void
    {
        $response = $this->actingAsJwt($this->membro)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => ['Bruno@Example.com', 'bruno@example.com']])
            ->assertCreated()
            ->assertJsonCount(1, 'invites')
            ->assertJsonPath('invites.0.email', 'bruno@example.com')
            ->assertJsonPath('invites.0.role', 'member');

        $link = $response->json('invites.0.link');
        $this->assertStringStartsWith(config('app.front_url').'/convite/', $link);
        $token = substr($link, strrpos($link, '/') + 1);

        $sent = $this->emails->sent('convite');
        $this->assertCount(1, $sent);
        $this->assertSame('bruno@example.com', $sent[0]->to);
        $this->assertSame($link, $sent[0]->data['link']);

        $invite = ProjectInvite::sole();
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertNotSame($token, $invite->token_hash);
        $this->assertTrue($invite->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
    }

    public function test_so_dono_convida_dono(): void
    {
        $this->actingAsJwt($this->membro)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => ['b@example.com'], 'role' => 'owner'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Só um dono convida outro dono.');

        $this->actingAsJwt($this->dona)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => ['b@example.com'], 'role' => 'owner'])
            ->assertCreated();
    }

    public function test_quem_ja_esta_no_projeto_nao_e_convidado(): void
    {
        $this->actingAsJwt($this->dona)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => [strtoupper($this->membro->email)]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('emails');

        $this->assertSame(0, ProjectInvite::count());
    }

    public function test_quem_esta_fora_recebe_404_nas_rotas_de_convite_e_membros(): void
    {
        $deFora = User::factory()->create();
        $this->invite($this->dona, 'b@example.com');
        $invite = ProjectInvite::sole();
        $member = $this->projeto->members()->where('user_id', $this->membro->id)->sole();
        $base = "/api/v1/projects/{$this->projeto->id}";

        $this->actingAsJwt($deFora)->getJson("{$base}/members")->assertNotFound();
        $this->actingAsJwt($deFora)->postJson("{$base}/invites", ['emails' => ['x@example.com']])->assertNotFound();
        $this->actingAsJwt($deFora)->postJson("{$base}/invites/{$invite->id}/resend")->assertNotFound();
        $this->actingAsJwt($deFora)->deleteJson("{$base}/invites/{$invite->id}")->assertNotFound();
        $this->actingAsJwt($deFora)->patchJson("{$base}/members/{$member->id}", ['role' => 'owner'])->assertNotFound();
        $this->actingAsJwt($deFora)->deleteJson("{$base}/members/{$member->id}")->assertNotFound();

        $this->assertNull($invite->fresh()->canceled_at);
    }

    public function test_convite_de_outro_projeto_nao_e_achado_pelo_caminho_deste(): void
    {
        $outro = Project::factory()->for($this->dona)->create();
        $this->invite($this->dona, 'b@example.com');
        $invite = ProjectInvite::sole();

        $this->actingAsJwt($this->dona)->deleteJson("/api/v1/projects/{$outro->id}/invites/{$invite->id}")->assertNotFound();
    }

    public function test_o_link_sem_login_mostra_so_o_nome_quem_convidou_e_o_email_escondido(): void
    {
        $token = $this->invite($this->dona, 'carla@empresa.com');

        $response = $this->postJson('/api/v1/public/invites/lookup', ['token' => $token])
            ->assertOk()
            ->assertExactJson([
                'state' => 'pending',
                'project' => 'Reforma da cozinha',
                'invited_by' => 'Ana',
                'email_hint' => 'c***@empresa.com',
                'role' => 'member',
                'has_account' => false,
            ]);

        $this->assertStringNotContainsString('segredo', $response->getContent());
        $this->assertStringNotContainsString('carla@', $response->getContent());

        User::factory()->create(['email' => 'carla@empresa.com']);
        $this->postJson('/api/v1/public/invites/lookup', ['token' => $token])->assertJsonPath('has_account', true);

        $this->postJson('/api/v1/public/invites/lookup', ['token' => str_repeat('a', 48)])->assertNotFound();
    }

    public function test_logado_com_outro_email_nao_ve_o_projeto(): void
    {
        $token = $this->invite($this->dona, 'carla@empresa.com');
        $outra = User::factory()->create(['email' => 'outra@example.com']);

        $this->actingAsJwt($outra)
            ->postJson('/api/v1/invites/lookup', ['token' => $token])
            ->assertOk()
            ->assertExactJson(['state' => 'pending', 'email_hint' => 'c***@empresa.com', 'for_you' => false, 'email_verified' => true]);

        $this->actingAsJwt($outra)
            ->postJson('/api/v1/invites/accept', ['token' => $token])
            ->assertForbidden()
            ->assertJsonPath('message', 'Este convite é para outro e-mail.');

        $this->assertFalse($this->projeto->members()->where('user_id', $outra->id)->exists());
    }

    public function test_aceitar_pede_o_email_confirmado(): void
    {
        $token = $this->invite($this->dona, 'carla@empresa.com');
        $carla = User::factory()->unverified()->create(['email' => 'carla@empresa.com']);

        $this->actingAsJwt($carla)->postJson('/api/v1/invites/lookup', ['token' => $token])
            ->assertJsonPath('for_you', true)
            ->assertJsonPath('email_verified', false)
            ->assertJsonPath('project', 'Reforma da cozinha');

        $this->actingAsJwt($carla)
            ->postJson('/api/v1/invites/accept', ['token' => $token])
            ->assertForbidden()
            ->assertJsonPath('message', 'Confirme seu e-mail para aceitar o convite.');
    }

    public function test_aceitar_poe_no_projeto_vale_uma_vez_e_avisa_quem_convidou(): void
    {
        $token = $this->invite($this->membro, 'carla@empresa.com');
        $carla = User::factory()->create(['email' => 'Carla@Empresa.com', 'name' => 'Carla']);

        $this->actingAsJwt($carla)
            ->postJson('/api/v1/invites/accept', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('project_id', $this->projeto->id);

        $member = $this->projeto->members()->where('user_id', $carla->id)->sole();
        $this->assertSame('member', $member->role);
        $this->assertNotNull($member->sees_messages_since, 'convite padrão vê a conversa só a partir de agora');

        $this->actingAsJwt($carla)->getJson("/api/v1/projects/{$this->projeto->id}")->assertOk();

        $this->actingAsJwt($carla)
            ->postJson('/api/v1/invites/accept', ['token' => $token])
            ->assertStatus(410)
            ->assertJsonPath('message', 'Este convite já foi usado.');

        $aviso = Notice::where('user_id', $this->membro->id)->where('kind', 'convite_aceito')->sole();
        $this->assertSame('Carla entrou no projeto Reforma da cozinha.', $aviso->text);
        $this->assertSame("/projetos/{$this->projeto->id}", $aviso->link);

        $this->postJson('/api/v1/public/invites/lookup', ['token' => $token])->assertExactJson(['state' => 'accepted', 'has_account' => false]);
    }

    public function test_convite_com_historico_ve_a_conversa_desde_o_comeco(): void
    {
        $token = $this->invite($this->dona, 'carla@empresa.com', ['full_history' => true, 'role' => 'owner']);
        $carla = User::factory()->create(['email' => 'carla@empresa.com']);

        $this->actingAsJwt($carla)->postJson('/api/v1/invites/accept', ['token' => $token])->assertOk();

        $member = $this->projeto->members()->where('user_id', $carla->id)->sole();
        $this->assertSame('owner', $member->role);
        $this->assertNull($member->sees_messages_since);
    }

    /**
     * Abrir o histórico é do dono (ADR-026): um membro que entrou "só a partir
     * de agora" convidava um e-mail seu com o histórico e lia o que veio antes.
     */
    public function test_so_dono_convida_com_o_historico(): void
    {
        $this->actingAsJwt($this->membro)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => ['outra@example.com'], 'full_history' => true])
            ->assertForbidden()
            ->assertJsonPath('message', 'Só um dono abre o histórico da conversa.');
        $this->assertDatabaseMissing('project_invites', ['email' => 'outra@example.com']);

        // Sem o histórico, o membro convida normalmente
        $this->actingAsJwt($this->membro)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites", ['emails' => ['outra@example.com'], 'full_history' => false])
            ->assertCreated();
    }

    public function test_convite_vencido_nao_vale(): void
    {
        $token = $this->invite($this->dona, 'carla@empresa.com');
        $carla = User::factory()->create(['email' => 'carla@empresa.com']);

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->postJson('/api/v1/public/invites/lookup', ['token' => $token])->assertExactJson(['state' => 'expired', 'has_account' => false]);
        $this->actingAsJwt($carla)
            ->postJson('/api/v1/invites/accept', ['token' => $token])
            ->assertStatus(410)
            ->assertJsonPath('message', 'Este convite venceu. Peça outro a quem convidou.');
    }

    public function test_convidar_de_novo_troca_o_link_e_cancelar_derruba(): void
    {
        $antigo = $this->invite($this->membro, 'carla@empresa.com');
        $novo = $this->invite($this->membro, 'carla@empresa.com');

        $this->postJson('/api/v1/public/invites/lookup', ['token' => $antigo])->assertJsonPath('state', 'canceled');
        $this->postJson('/api/v1/public/invites/lookup', ['token' => $novo])->assertJsonPath('state', 'pending');

        $pendente = ProjectInvite::pending()->sole();
        $outroMembro = User::factory()->create();
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $outroMembro->id]);

        // Membro que não convidou não cancela; a dona cancela
        $this->actingAsJwt($outroMembro)
            ->deleteJson("/api/v1/projects/{$this->projeto->id}/invites/{$pendente->id}")
            ->assertForbidden();
        $this->actingAsJwt($this->dona)
            ->deleteJson("/api/v1/projects/{$this->projeto->id}/invites/{$pendente->id}")
            ->assertNoContent();

        $this->postJson('/api/v1/public/invites/lookup', ['token' => $novo])->assertJsonPath('state', 'canceled');
    }

    public function test_reenviar_manda_um_link_novo(): void
    {
        $antigo = $this->invite($this->membro, 'carla@empresa.com');
        $invite = ProjectInvite::sole();

        $link = $this->actingAsJwt($this->membro)
            ->postJson("/api/v1/projects/{$this->projeto->id}/invites/{$invite->id}/resend")
            ->assertOk()
            ->json('invite.link');

        $this->assertCount(2, $this->emails->sent('convite'));
        $this->assertStringNotContainsString($antigo, $link);
        $this->postJson('/api/v1/public/invites/lookup', ['token' => $antigo])->assertJsonPath('state', 'canceled');
    }

    public function test_cadastro_pelo_convite_usa_o_email_do_convite(): void
    {
        $token = $this->invite($this->dona, 'bruno@empresa.com');

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Bruno',
            'email' => 'outro@example.com',
            'password' => 'SenhaForte#2026',
            'password_confirmation' => 'SenhaForte#2026',
            'invite_token' => $token,
        ])->assertOk()->assertJsonPath('user.email', 'bruno@empresa.com')->assertJsonPath('user.email_verified', false);

        $bruno = User::where('email', 'bruno@empresa.com')->sole();
        $this->assertFalse(User::where('email', 'outro@example.com')->exists());

        // Confirma o código e aceita
        $codes = $this->emails->sent('codigo');
        $this->actingAsJwt($bruno)->postJson('/api/v1/auth/email/verify', ['code' => end($codes)->data['code']])->assertOk();
        $this->actingAsJwt($bruno->fresh())->postJson('/api/v1/invites/accept', ['token' => $token])->assertOk();
        $this->assertTrue($this->projeto->members()->where('user_id', $bruno->id)->exists());
    }

    public function test_cadastro_com_convite_que_nao_vale_e_recusado(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Bruno',
            'email' => 'bruno@empresa.com',
            'password' => 'SenhaForte#2026',
            'password_confirmation' => 'SenhaForte#2026',
            'invite_token' => str_repeat('b', 48),
        ])->assertUnprocessable()->assertJsonValidationErrors('invite_token');
    }

    public function test_quem_tem_conta_confirmada_ve_o_convite_no_sino_e_aceita_por_la(): void
    {
        $carla = User::factory()->create(['email' => 'carla@empresa.com']);
        $this->invite($this->dona, 'carla@empresa.com');

        $aviso = Notice::where('user_id', $carla->id)->sole();
        $this->assertSame('convite', $aviso->kind);
        $this->assertSame('/avisos', $aviso->link);

        $id = $this->actingAsJwt($carla)
            ->getJson('/api/v1/invites')
            ->assertOk()
            ->assertJsonPath('data.0.project', 'Reforma da cozinha')
            ->assertJsonPath('data.0.invited_by', 'Ana')
            ->json('data.0.id');

        // Outra pessoa não acha o convite pelo id
        $this->actingAsJwt($this->membro)->postJson("/api/v1/invites/{$id}/accept")->assertNotFound();

        $this->actingAsJwt($carla)->postJson("/api/v1/invites/{$id}/accept")->assertOk();
        $this->actingAsJwt($carla)->getJson('/api/v1/invites')->assertJsonCount(0, 'data');
    }

    public function test_conta_sem_email_confirmado_nao_lista_convites(): void
    {
        $carla = User::factory()->unverified()->create(['email' => 'carla@empresa.com']);
        $this->invite($this->dona, 'carla@empresa.com');

        $this->assertSame(0, Notice::where('user_id', $carla->id)->count());
        $this->actingAsJwt($carla)->getJson('/api/v1/invites')->assertJsonCount(0, 'data');
    }

    public function test_recusar_o_convite(): void
    {
        $carla = User::factory()->create(['email' => 'carla@empresa.com']);
        $token = $this->invite($this->dona, 'carla@empresa.com');
        $invite = ProjectInvite::sole();

        $this->actingAsJwt($carla)->postJson("/api/v1/invites/{$invite->id}/decline")->assertNoContent();

        $this->postJson('/api/v1/public/invites/lookup', ['token' => $token])->assertJsonPath('state', 'declined');
        $this->assertFalse($this->projeto->members()->where('user_id', $carla->id)->exists());
    }

    public function test_membros_e_convites_pendentes_aparecem_para_quem_esta_no_projeto(): void
    {
        $this->invite($this->membro, 'carla@empresa.com');

        $this->actingAsJwt($this->membro)
            ->getJson("/api/v1/projects/{$this->projeto->id}/members")
            ->assertOk()
            ->assertJsonPath('my_role', 'member')
            ->assertJsonCount(2, 'members')
            ->assertJsonPath('members.0.name', 'Ana')
            ->assertJsonPath('members.0.role', 'owner')
            ->assertJsonPath('members.1.is_me', true)
            ->assertJsonPath('invites.0.email', 'carla@empresa.com')
            ->assertJsonPath('invites.0.invited_by', 'Caio')
            ->assertJsonPath('invites.0.mine', true)
            ->assertJsonMissingPath('invites.0.link');

        $this->actingAsJwt($this->membro)
            ->getJson("/api/v1/projects/{$this->projeto->id}")
            ->assertJsonPath('data.my_role', 'member')
            ->assertJsonPath('data.member_count', 2);
    }
}
