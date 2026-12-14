<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\JwtService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Login, registro e logout: validação, limite de tentativas e revogação do JWT.
 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const SENHA = 'SenhaForte#2026';

    public function test_login_entrega_o_token_so_em_cookie_httponly(): void
    {
        $user = User::factory()->create(['password' => self::SENHA]);

        $response = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertOk()
            ->assertJsonStructure(['user' => ['name', 'email']])
            ->assertJsonMissingPath('token');

        $cookie = $response->getCookie('token', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
    }

    public function test_cookie_e_secure_em_producao(): void
    {
        $user = User::factory()->create(['password' => self::SENHA]);
        config(['app.env' => 'production']);

        $cookie = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->getCookie('token', false);

        $this->assertTrue($cookie->isSecure());
    }

    public function test_401_apaga_o_cookie_do_token(): void
    {
        $this->withCredentials()
            ->withUnencryptedCookie('token', 'token-invalido')
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertCookieExpired('token');
    }

    public function test_login_com_senha_errada_devolve_401_em_portugues(): void
    {
        $user = User::factory()->create(['password' => self::SENHA]);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'errada'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'E-mail ou senha incorretos.');
    }

    public function test_login_valida_a_entrada_em_vez_de_quebrar(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'a@b.com', 'password' => ['array']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_bloqueia_apos_cinco_tentativas_por_minuto(): void
    {
        $user = User::factory()->create(['password' => self::SENHA]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'errada'])
                ->assertUnauthorized();
        }

        // Nem a senha certa passa enquanto o limite estiver ativo
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertTooManyRequests();
    }

    public function test_cadastros_nao_gastam_a_cota_de_login(): void
    {
        $user = User::factory()->create(['password' => self::SENHA]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => "x{$i}@example.com", 'password' => 'fraca']);
        }

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertOk();
    }

    public function test_registro_bloqueia_apos_dez_tentativas_por_hora(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => "x{$i}@example.com", 'password' => 'fraca'])
                ->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => 'nova@example.com', 'password' => self::SENHA])
            ->assertTooManyRequests();
    }

    public function test_registro_com_senha_fraca_explica_o_motivo_em_portugues(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Fulano',
            'email' => 'fulano@example.com',
            'password' => 'curta',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'A senha deve ter pelo menos 12 caracteres.');
    }

    public function test_registro_com_email_ja_cadastrado_explica_o_motivo(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Outra pessoa',
            'email' => $user->email,
            'password' => self::SENHA,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Este e-mail já está cadastrado.');
    }

    public function test_logout_invalida_o_token_usado(): void
    {
        $user = User::factory()->create(['password' => self::SENHA]);
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->getCookie('token', false)
            ->getValue();

        $comCookie = fn () => $this->withCredentials()->withUnencryptedCookie('token', $token);

        $comCookie()->getJson('/api/v1/auth/me')->assertOk();
        $comCookie()->postJson('/api/v1/auth/logout')->assertOk()->assertCookieExpired('token');

        $comCookie()->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_rate_limit_usa_o_ip_real_repassado_pelo_proxy_do_front(): void
    {
        config(['services.front_proxy.secret' => 'segredo-do-proxy']);
        $user = User::factory()->create(['password' => self::SENHA]);
        $viaProxy = fn (string $ip) => $this->withHeaders([
            'X-Rumo-Proxy-Secret' => 'segredo-do-proxy',
            'X-Rumo-Client-Ip' => $ip,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $viaProxy('203.0.113.10')->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'errada']);
        }

        // Mesmo IP do proxy, mas outro usuário real: não herda o bloqueio
        $viaProxy('203.0.113.20')->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertOk();
        $viaProxy('203.0.113.10')->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertTooManyRequests();
    }

    public function test_ip_forjado_sem_o_segredo_do_proxy_e_recusado(): void
    {
        config(['services.front_proxy.secret' => 'segredo-do-proxy']);
        $user = User::factory()->create(['password' => self::SENHA]);

        // Segredo errado ou ausente: o pedido veio direto na API e nem chega a
        // tentar a senha, com qualquer IP que diga ter
        $this->withHeaders(['X-Rumo-Proxy-Secret' => 'chute', 'X-Rumo-Client-Ip' => '198.51.100.1'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertForbidden();
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.2'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::SENHA])
            ->assertForbidden();
    }

    /**
     * Com TRUSTED_PROXIES=* no Render, o X-Forwarded-For vira o IP do pedido,
     * e o Render não limpa o que o cliente manda: trocar o header a cada
     * tentativa escapava do limite de login, cadastro, link público e prévia
     * do convite. Essas rotas agora só aceitam o pedido vindo do front.
     */
    public function test_rotas_do_navegador_exigem_o_segredo_do_proxy(): void
    {
        config(['services.front_proxy.secret' => 'segredo-do-proxy']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Pessoa', 'email' => 'nova@example.com', 'password' => self::SENHA, 'password_confirmation' => self::SENHA,
        ])->assertForbidden();
        $this->getJson('/api/v1/public/shares/'.str_repeat('a', 32))->assertForbidden();
        $this->postJson('/api/v1/public/invites/lookup', ['token' => str_repeat('a', 48)])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'nova@example.com']);

        // O terminal continua chamando a API direto
        $this->postJson('/api/v1/terminal/login', ['device_name' => 'notebook'])->assertSuccessful();
    }

    public function test_em_producao_sem_segredo_as_rotas_do_navegador_falham_fechadas(): void
    {
        config(['services.front_proxy.secret' => null]);
        $this->app->detectEnvironment(fn () => 'production');

        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'x'])->assertStatus(503);
    }

    public function test_logout_nao_derruba_as_outras_sessoes(): void
    {
        $user = User::factory()->create();
        $sessaoA = $this->tokenDe($user);
        $sessaoB = $this->tokenDe($user);

        $this->withToken($sessaoA)->postJson('/api/v1/auth/logout')->assertOk();

        $this->withToken($sessaoB)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_token_antigo_sem_jti_e_recusado(): void
    {
        $user = User::factory()->create();
        $legado = JWT::encode(['id' => $user->id, 'exp' => time() + 3600], self::TEST_JWT_SECRET, 'HS256');

        $this->withToken($legado)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    private function tokenDe(User $user): string
    {
        return app(JwtService::class)->encode($user->id);
    }
}
