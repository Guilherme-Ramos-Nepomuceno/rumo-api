<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Counter;
use App\Models\CounterEntry;
use App\Models\Objective;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Conta: perfil, senha, sair de todos os dispositivos, exportação e exclusão.
 */
class AccountTest extends TestCase
{
    use RefreshDatabase;

    private const SENHA = 'SenhaForte#2026';

    private const NOVA_SENHA = 'OutraSenha#2027';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => self::SENHA]);
    }

    private function comToken(string $token)
    {
        return $this->withCredentials()->withUnencryptedCookie('token', $token);
    }

    private function token(?User $user = null): string
    {
        $user = ($user ?? $this->user)->fresh();

        return app(JwtService::class)->encode($user->id, $user->token_version);
    }

    // ---------------------------------------------------------------------
    // Perfil
    // ---------------------------------------------------------------------

    public function test_edita_o_nome_sem_pedir_senha(): void
    {
        $this->actingAsJwt($this->user)
            ->patchJson('/api/v1/account', ['name' => 'Ana Souza'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Ana Souza');

        $this->assertSame('Ana Souza', $this->user->fresh()->name);
    }

    public function test_trocar_o_email_exige_a_senha_atual(): void
    {
        $this->actingAsJwt($this->user)
            ->patchJson('/api/v1/account', ['email' => 'nova@example.com'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', 'Informe a senha atual.');
        $this->actingAsJwt($this->user)
            ->patchJson('/api/v1/account', ['email' => 'nova@example.com', 'current_password' => 'errada'])
            ->assertUnprocessable();

        $this->assertSame('ana@example.com', $this->user->fresh()->email);

        $this->actingAsJwt($this->user)
            ->patchJson('/api/v1/account', ['email' => 'nova@example.com', 'current_password' => self::SENHA])
            ->assertOk()
            ->assertJsonPath('user.email', 'nova@example.com');
    }

    public function test_nao_troca_para_um_email_de_outra_conta(): void
    {
        User::factory()->create(['email' => 'outra@example.com']);

        $this->actingAsJwt($this->user)
            ->patchJson('/api/v1/account', ['email' => 'outra@example.com', 'current_password' => self::SENHA])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Este e-mail já está cadastrado.');
    }

    // ---------------------------------------------------------------------
    // Senha e sessões
    // ---------------------------------------------------------------------

    public function test_trocar_a_senha_derruba_as_outras_sessoes_e_renova_esta(): void
    {
        $outraSessao = $this->token();
        $estaSessao = $this->token();

        $response = $this->comToken($estaSessao)->putJson('/api/v1/account/password', [
            'current_password' => self::SENHA,
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ])->assertOk();

        $this->assertTrue(Hash::check(self::NOVA_SENHA, $this->user->fresh()->password));
        $this->comToken($outraSessao)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $tokenNovo = $response->getCookie('token', false)->getValue();
        $this->comToken($tokenNovo)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_trocar_a_senha_valida_senha_atual_regras_e_confirmacao(): void
    {
        $this->actingAsJwt($this->user)->putJson('/api/v1/account/password', [
            'current_password' => 'errada',
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Senha incorreta.');

        $this->actingAsJwt($this->user)->putJson('/api/v1/account/password', [
            'current_password' => self::SENHA,
            'password' => 'fraca',
            'password_confirmation' => 'fraca',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->actingAsJwt($this->user)->putJson('/api/v1/account/password', [
            'current_password' => self::SENHA,
            'password' => self::NOVA_SENHA,
            'password_confirmation' => 'diferente',
        ])->assertUnprocessable()->assertJsonPath('errors.password.0', 'A confirmação da senha não confere.');

        $this->assertTrue(Hash::check(self::SENHA, $this->user->fresh()->password));
    }

    public function test_sair_de_todos_os_dispositivos_invalida_todos_os_tokens(): void
    {
        $sessaoA = $this->token();
        $sessaoB = $this->token();

        $this->comToken($sessaoA)->postJson('/api/v1/auth/logout-all')
            ->assertOk()
            ->assertCookieExpired('token');

        $this->comToken($sessaoA)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->comToken($sessaoB)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Um login novo funciona normalmente
        $novo = $this->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => self::SENHA])
            ->getCookie('token', false)->getValue();
        $this->comToken($novo)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_acoes_com_senha_tem_limite_de_tentativas(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->actingAsJwt($this->user)->deleteJson('/api/v1/account', ['password' => 'chute'])->assertUnprocessable();
        }

        $this->actingAsJwt($this->user)->deleteJson('/api/v1/account', ['password' => self::SENHA])
            ->assertTooManyRequests();
        $this->assertModelExists($this->user);
    }

    public function test_limite_da_conta_e_por_usuario_e_nao_global(): void
    {
        $outro = User::factory()->create(['password' => self::SENHA]);

        // Como em produção: cada request começa sem usuário autenticado
        // (nos testes o guard "lembra" o usuário do request anterior)
        $semUsuarioLembrado = function () {
            $this->app['auth']->forgetGuards();

            return $this;
        };

        for ($i = 0; $i < 5; $i++) {
            $semUsuarioLembrado()->actingAsJwt($this->user)->deleteJson('/api/v1/account', ['password' => 'chute']);
        }

        $semUsuarioLembrado()->actingAsJwt($this->user)
            ->patchJson('/api/v1/account', ['name' => 'Bloqueado'])
            ->assertTooManyRequests();
        $semUsuarioLembrado()->actingAsJwt($outro)
            ->patchJson('/api/v1/account', ['name' => 'Outra pessoa'])
            ->assertOk();
    }

    // ---------------------------------------------------------------------
    // Exportar e excluir (LGPD)
    // ---------------------------------------------------------------------

    public function test_exporta_todos_os_dados_do_usuario_e_nada_de_outros(): void
    {
        $categoria = Category::factory()->for($this->user)->create(['label' => 'Projetos']);
        $tarefa = Task::factory()->for($this->user)->create(['title' => 'Minha tarefa', 'category_id' => $categoria->id]);
        Subtask::factory()->for($tarefa)->create(['title' => 'Etapa 1']);
        $objetivo = Objective::factory()->for($this->user)->create(['title' => 'Meu objetivo']);
        $objetivo->tasks()->attach($tarefa->id);
        Task::factory()->for(User::factory())->create(['title' => 'Tarefa de outra pessoa']);
        $agua = Counter::create(['user_id' => $this->user->id, 'kind' => 'water', 'label' => 'Água', 'measure' => 'ml', 'step' => 500, 'daily_goal' => 4000]);
        CounterEntry::create(['counter_id' => $agua->id, 'date' => '2026-11-26', 'amount' => 500]);

        $response = $this->actingAsJwt($this->user)->getJson('/api/v1/account/export')
            ->assertOk()
            ->assertHeader('Content-Disposition')
            ->assertJsonPath('profile.email', 'ana@example.com')
            ->assertJsonPath('categories.0.label', 'Projetos')
            ->assertJsonPath('tasks.0.title', 'Minha tarefa')
            ->assertJsonPath('tasks.0.subtasks.0.title', 'Etapa 1')
            ->assertJsonPath('objectives.0.title', 'Meu objetivo')
            ->assertJsonPath('objectives.0.task_ids.0', $tarefa->id)
            ->assertJsonPath('counters.0.label', 'Água')
            ->assertJsonPath('counters.0.entries.0.amount', 500)
            ->assertJsonCount(1, 'tasks');

        $this->assertStringNotContainsString('password', $response->getContent());
        $this->assertStringNotContainsString('Tarefa de outra pessoa', $response->getContent());
    }

    public function test_excluir_conta_exige_senha_e_apaga_tudo_do_usuario(): void
    {
        $categoria = Category::factory()->for($this->user)->create();
        $tarefa = Task::factory()->for($this->user)->create(['category_id' => $categoria->id]);
        $objetivo = Objective::factory()->for($this->user)->create();
        $deOutro = Task::factory()->for(User::factory())->create();

        $this->actingAsJwt($this->user)->deleteJson('/api/v1/account', ['password' => 'errada'])
            ->assertUnprocessable();
        $this->assertModelExists($this->user);

        $this->actingAsJwt($this->user)->deleteJson('/api/v1/account', ['password' => self::SENHA])
            ->assertNoContent()
            ->assertCookieExpired('token');

        $this->assertModelMissing($this->user);
        $this->assertModelMissing($tarefa);
        $this->assertModelMissing($categoria);
        $this->assertModelMissing($objetivo);
        $this->assertModelExists($deOutro);
    }
}
