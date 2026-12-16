<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TerminalToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * O terminal (ADR-030): `rumo login` aprovado no navegador, o token pessoal
 * com escopo e projetos, só fora do navegador e só nas rotas marcadas, e o
 * que se faz por ele aparece como "pelo terminal".
 */
class TerminalTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $bruno;

    private User $davi;

    private Project $obra;

    private Project $outro;

    private Task $orcar;

    private Task $pintar;

    private Task $pessoal;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-09 13:00:00', 'UTC'));
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->davi = User::factory()->create(['name' => 'Davi']);
        $this->obra = Project::factory()->for($this->ana)->create(['title' => 'Reforma da cozinha']);
        ProjectMember::create(['project_id' => $this->obra->id, 'user_id' => $this->bruno->id]);
        $this->outro = Project::factory()->for($this->ana)->create(['title' => 'Festa de fim de ano']);
        $this->orcar = $this->task(['title' => 'Orçar a bancada', 'project_id' => $this->obra->id]);
        $this->pintar = $this->task(['title' => 'Orçar os balões', 'project_id' => $this->outro->id]);
        $this->pessoal = $this->task(['title' => 'Orçar o seguro do carro', 'project_id' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function task(array $extra): Task
    {
        return Task::factory()->create([
            'user_id' => $this->ana->id,
            'category_id' => null,
            'status' => 'pending',
            'tracks_time' => true,
            'elapsed_time' => 0,
            'active_started_at' => null,
            'completed_at' => null,
            ...$extra,
        ]);
    }

    /** O terminal, sem sessão do navegador: só o token no cabeçalho. */
    private function terminal(?string $token = null): static
    {
        $this->flushHeaders();
        $this->withCredentials = false;
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        return $token === null ? $this : $this->withToken($token);
    }

    /** @return array{device_code: string, user_code: string} */
    private function startLogin(string $device = 'Notebook da Ana'): array
    {
        return $this->terminal()->postJson('/api/v1/terminal/login', ['device_name' => $device])
            ->assertCreated()
            ->json();
    }

    /** O ciclo inteiro: pedir, aprovar no navegador e trocar pelo token. */
    private function loginToken(User $user, string $scope = 'write', ?array $projects = null): string
    {
        $login = $this->startLogin();
        $this->flushHeaders();
        $this->actingAsJwt($user)
            ->postJson('/api/v1/terminal/logins/approve', ['code' => $login['user_code'], 'scope' => $scope, 'projects' => $projects])
            ->assertOk();

        return $this->terminal()->postJson('/api/v1/terminal/login/poll', ['device_code' => $login['device_code']])
            ->assertOk()
            ->json('token');
    }

    public function test_login_aprovado_no_navegador_entrega_o_token_uma_vez(): void
    {
        $login = $this->startLogin();
        $this->assertMatchesRegularExpression('/^[A-Z]{4}-[A-Z]{4}$/', $login['user_code']);
        $this->assertStringEndsWith('/terminal?codigo='.$login['user_code'], $login['verification_url']);

        $this->terminal()->postJson('/api/v1/terminal/login/poll', ['device_code' => $login['device_code']])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending');

        // O navegador mostra o aparelho antes de aprovar; o código aceita minúsculas e sem traço
        $this->flushHeaders();
        $this->actingAsJwt($this->ana)
            ->postJson('/api/v1/terminal/logins/lookup', ['code' => strtolower(str_replace('-', '', $login['user_code']))])
            ->assertOk()
            ->assertJsonPath('device_name', 'Notebook da Ana');
        $this->postJson('/api/v1/terminal/logins/approve', ['code' => $login['user_code'], 'scope' => 'write'])->assertOk();

        $token = $this->terminal()->postJson('/api/v1/terminal/login/poll', ['device_code' => $login['device_code']])
            ->assertOk()
            ->assertJsonPath('name', 'Ana')
            ->json('token');
        $this->assertStringStartsWith('rumo_', $token);

        // Só o hash fica no banco, e o pedido não entrega o token de novo
        $this->assertDatabaseMissing('terminal_tokens', ['token_hash' => $token]);
        $this->assertDatabaseHas('terminal_tokens', ['token_hash' => hash('sha256', $token), 'name' => 'Notebook da Ana']);
        $this->postJson('/api/v1/terminal/login/poll', ['device_code' => $login['device_code']])->assertStatus(410);

        // A pessoa fica sabendo pelo sino
        $this->assertSame(1, Notice::where('user_id', $this->ana->id)->where('kind', 'terminal')->count());
        $this->terminal($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('name', 'Ana');
    }

    public function test_pedido_recusado_ou_vencido_nao_entrega_nada(): void
    {
        $login = $this->startLogin();
        $this->flushHeaders();
        $this->actingAsJwt($this->ana)->postJson('/api/v1/terminal/logins/deny', ['code' => $login['user_code']])->assertOk();
        $this->terminal()->postJson('/api/v1/terminal/login/poll', ['device_code' => $login['device_code']])
            ->assertStatus(403)
            ->assertJsonPath('status', 'denied');

        $velho = $this->startLogin();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->terminal()->postJson('/api/v1/terminal/login/poll', ['device_code' => $velho['device_code']])->assertStatus(410);
        $this->flushHeaders();
        $this->actingAsJwt($this->ana)->postJson('/api/v1/terminal/logins/lookup', ['code' => $velho['user_code']])->assertNotFound();
        $this->postJson('/api/v1/terminal/logins/approve', ['code' => $velho['user_code'], 'scope' => 'write'])->assertNotFound();

        // O segredo errado não acha pedido nenhum
        $this->terminal()->postJson('/api/v1/terminal/login/poll', ['device_code' => 'nada'])->assertStatus(410);
    }

    public function test_aprovar_so_com_projetos_da_pessoa(): void
    {
        $alheio = Project::factory()->for($this->davi)->create();
        $login = $this->startLogin();
        $this->flushHeaders();

        $this->actingAsJwt($this->ana)
            ->postJson('/api/v1/terminal/logins/approve', ['code' => $login['user_code'], 'scope' => 'write', 'projects' => [$alheio->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('projects');
        $this->postJson('/api/v1/terminal/logins/approve', ['code' => $login['user_code'], 'scope' => 'write', 'projects' => []])
            ->assertUnprocessable();
        $this->postJson('/api/v1/terminal/logins/approve', ['code' => $login['user_code'], 'scope' => 'tudo'])
            ->assertUnprocessable();
    }

    public function test_token_so_vale_nas_rotas_do_terminal(): void
    {
        $token = $this->loginToken($this->ana);

        $this->terminal($token)->getJson('/api/v1/tasks')->assertOk();
        $this->getJson('/api/v1/habits')->assertForbidden();
        $this->getJson('/api/v1/terminal/tokens')->assertForbidden();
        $this->getJson('/api/v1/account/export')->assertForbidden();
        $this->deleteJson('/api/v1/account', ['password' => 'qualquer'])->assertForbidden();
        $this->postJson('/api/v1/projects', ['title' => 'Novo'])->assertForbidden();
        $this->postJson('/api/v1/terminal/logins/approve', ['code' => 'BCDF-GHJK', 'scope' => 'write'])->assertForbidden();
    }

    public function test_token_so_de_leitura_nao_escreve_mas_sai(): void
    {
        $token = $this->loginToken($this->ana, 'read');

        $this->terminal($token)->getJson("/api/v1/projects/{$this->obra->id}")->assertOk();
        $this->postJson("/api/v1/tasks/{$this->orcar->id}/play")->assertForbidden()->assertJsonPath('message', 'Este token é só de leitura.');
        $this->postJson("/api/v1/projects/{$this->obra->id}/messages", ['body' => 'oi'])->assertForbidden();
        $this->assertSame(0, Message::count());

        $this->deleteJson('/api/v1/terminal/session')->assertNoContent();
        $this->getJson('/api/v1/tasks')->assertUnauthorized();
    }

    public function test_token_nao_vale_vindo_do_navegador(): void
    {
        $token = $this->loginToken($this->ana);

        $this->terminal($token)->withHeader('X-Rumo-Proxy-Secret', 'qualquer')->getJson('/api/v1/tasks')->assertUnauthorized();
        $this->terminal($token)->withHeader('Origin', 'https://exemplo.test')->getJson('/api/v1/tasks')->assertUnauthorized();
        $this->terminal($token)->withCredentials()->withUnencryptedCookie('token', 'qualquer')->getJson('/api/v1/tasks')->assertUnauthorized();
        $this->terminal($token)->getJson('/api/v1/tasks')->assertOk();
    }

    public function test_revogar_corta_o_acesso_na_proxima_chamada(): void
    {
        $token = $this->loginToken($this->ana);
        $this->terminal($token)->getJson('/api/v1/tasks')->assertOk();

        $this->flushHeaders();
        $lista = $this->actingAsJwt($this->ana)->getJson('/api/v1/terminal/tokens')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Notebook da Ana')
            ->assertJsonPath('data.0.scope', 'write')
            ->assertJsonMissingPath('data.0.token_hash');
        $this->assertNotNull($lista->json('data.0.last_used_at'));
        $id = $lista->json('data.0.id');

        // A exportação da conta leva o aparelho e o uso, nunca o token
        $export = $this->getJson('/api/v1/account/export')->assertOk();
        $this->assertSame('Notebook da Ana', $export->json('terminal_tokens.0.name'));
        $this->assertStringNotContainsString(hash('sha256', $token), $export->getContent());

        // O token de outra pessoa não existe para quem não é dono dele
        $this->flushHeaders();
        $this->actingAsJwt($this->bruno)->getJson('/api/v1/terminal/tokens')->assertJsonCount(0, 'data');
        $this->deleteJson("/api/v1/terminal/tokens/{$id}")->assertNotFound();

        $this->flushHeaders();
        $this->actingAsJwt($this->ana)->deleteJson("/api/v1/terminal/tokens/{$id}")->assertNoContent();
        $this->terminal($token)->getJson('/api/v1/tasks')->assertUnauthorized();
    }

    public function test_sair_de_todos_e_token_parado_derrubam_o_terminal(): void
    {
        $token = $this->loginToken($this->ana);
        $this->flushHeaders();
        $this->actingAsJwt($this->ana)->postJson('/api/v1/auth/logout-all')->assertOk();
        $this->terminal($token)->getJson('/api/v1/tasks')->assertUnauthorized();

        $parado = $this->loginToken($this->bruno);
        Carbon::setTestNow(now()->addDays(91));
        $this->terminal($parado)->getJson('/api/v1/tasks')->assertUnauthorized();
        $this->assertSame(0, TerminalToken::count());
    }

    public function test_token_de_alguns_projetos_ve_so_eles(): void
    {
        $token = $this->loginToken($this->ana, 'write', [$this->obra->id]);
        $this->terminal($token);

        $ids = collect($this->getJson('/api/v1/projects')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->obra->id], $ids);
        $this->getJson("/api/v1/projects/{$this->outro->id}")->assertNotFound();
        $this->getJson("/api/v1/projects/{$this->outro->id}/messages")->assertNotFound();
        $this->getJson("/api/v1/projects/{$this->outro->id}/export?format=md")->assertNotFound();
        $this->getJson("/api/v1/tasks/{$this->pintar->id}")->assertNotFound();
        $this->getJson("/api/v1/tasks/{$this->pessoal->id}")->assertNotFound();
        $this->postJson("/api/v1/tasks/{$this->pessoal->id}/play")->assertNotFound();

        // O Kanban e a busca também: nada de fora da lista, nem tarefa sem projeto
        $kanban = collect($this->getJson('/api/v1/tasks')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->orcar->id], $kanban);
        $achadas = collect($this->getJson('/api/v1/tasks/search?q=orçar')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->orcar->id], $achadas);

        // A sessão do navegador da mesma pessoa continua vendo tudo
        $this->flushHeaders();
        $this->actingAsJwt($this->ana)->getJson("/api/v1/tasks/{$this->pessoal->id}")->assertOk();
    }

    public function test_achar_tarefa_pelo_titulo_e_a_que_esta_comigo(): void
    {
        $token = $this->loginToken($this->ana);
        $this->terminal($token);

        $this->getJson('/api/v1/tasks/search?q=BANCADA')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->orcar->id)
            ->assertJsonPath('data.0.project_title', 'Reforma da cozinha');
        // % e _ são texto, não curinga
        $this->getJson('/api/v1/tasks/search?q=%25')->assertOk()->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/tasks/holding')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/tasks/{$this->orcar->id}/play")->assertOk();
        $this->getJson('/api/v1/tasks/holding')->assertOk()->assertJsonPath('data.0.id', $this->orcar->id);

        // Quem é de fora não acha nada
        $this->flushHeaders();
        $this->actingAsJwt($this->davi)->getJson('/api/v1/tasks/search?q=orçar')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/tasks/holding')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_ciclo_pelo_terminal_aparece_no_app_como_pelo_terminal(): void
    {
        $etapa = Subtask::factory()->for($this->orcar)->create(['title' => 'Medir a pia', 'order' => 0, 'completed' => false]);
        Subtask::factory()->for($this->orcar)->create(['title' => 'Pedir orçamento', 'order' => 1, 'completed' => false]);
        $token = $this->loginToken($this->ana);
        $this->terminal($token);

        $this->postJson("/api/v1/tasks/{$this->orcar->id}/play")->assertOk();
        $this->patchJson("/api/v1/subtasks/{$etapa->id}/tick")->assertOk();
        $this->postJson("/api/v1/tasks/{$this->orcar->id}/pause", ['release' => true, 'note' => 'falta ligar para a loja'])->assertOk();
        $this->postJson("/api/v1/projects/{$this->obra->id}/messages", ['body' => 'subi a versão 2'])->assertCreated();
        $this->postJson("/api/v1/tasks/{$this->orcar->id}/complete", ['actual_difficulty' => 'hard'])->assertOk();

        // Quem está no navegador vê tudo, com a marca do terminal
        $this->flushHeaders();
        $mensagens = collect($this->actingAsJwt($this->bruno)->getJson("/api/v1/projects/{$this->obra->id}/messages")->assertOk()->json('data'));
        $this->assertNotEmpty($mensagens);
        $this->assertTrue($mensagens->every(fn (array $m) => $m['via'] === 'terminal'));
        $this->assertTrue($mensagens->contains(fn (array $m) => $m['body'] === 'subi a versão 2'));
        $this->assertTrue($mensagens->contains(fn (array $m) => $m['event'] === 'completed'));
        $this->getJson("/api/v1/tasks/{$this->orcar->id}")->assertOk()->assertJsonPath('data.status', 'completed');

        // O que vem do navegador não leva a marca
        $this->postJson("/api/v1/projects/{$this->obra->id}/messages", ['body' => 'boa'])->assertCreated();
        $this->assertNull(Message::where('body', 'boa')->value('via'));
    }
}
