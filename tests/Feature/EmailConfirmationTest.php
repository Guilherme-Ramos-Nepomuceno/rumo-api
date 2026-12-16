<?php

namespace Tests\Feature;

use App\Email\EmailGateway;
use App\Email\RecordingEmailGateway;
use App\Models\EmailCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * E-mail confirmado por código (ADR-026): no cadastro e na troca de e-mail.
 * O código só sai pelo e-mail; nunca na resposta, e no banco só o hash.
 */
class EmailConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const SENHA = 'SenhaForte#2026';

    private RecordingEmailGateway $emails;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emails = new RecordingEmailGateway;
        $this->app->instance(EmailGateway::class, $this->emails);
        RateLimiter::clear('email-code');
    }

    /** O último código enviado, lido do e-mail como a pessoa leria. */
    private function lastCode(): string
    {
        $sent = $this->emails->sent('codigo');
        $this->assertNotEmpty($sent, 'nenhum código enviado');

        return (string) end($sent)->data['code'];
    }

    private function unverified(): User
    {
        return User::factory()->unverified()->create(['email' => 'ana@example.com', 'password' => self::SENHA]);
    }

    public function test_cadastro_nasce_por_confirmar_e_manda_o_codigo(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => self::SENHA,
        ])->assertOk()->assertJsonPath('user.email_verified', false);

        $sent = $this->emails->sent('codigo');
        $this->assertCount(1, $sent);
        $this->assertSame('ana@example.com', $sent[0]->to);
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', (string) $sent[0]->data['code']);

        // O código não volta na resposta, e o banco guarda só o hash
        $this->assertStringNotContainsString((string) $sent[0]->data['code'], $response->getContent());
        $stored = EmailCode::first();
        $this->assertNotSame((string) $sent[0]->data['code'], $stored->code_hash);
        $this->assertSame(64, strlen($stored->code_hash));
    }

    public function test_o_codigo_certo_confirma_o_email(): void
    {
        $user = $this->unverified();
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code')->assertAccepted();

        $this->actingAsJwt($user)
            ->postJson('/api/v1/auth/email/verify', ['code' => $this->lastCode()])
            ->assertOk()
            ->assertJsonPath('user.email_verified', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(0, EmailCode::count());
        $this->actingAsJwt($user)->getJson('/api/v1/auth/me')->assertJsonPath('email_verified', true);
    }

    public function test_codigo_errado_conta_tentativa_e_na_quinta_o_codigo_morre(): void
    {
        $user = $this->unverified();
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code');
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $_) {
            $this->actingAsJwt($user)
                ->postJson('/api/v1/auth/email/verify', ['code' => $wrong])
                ->assertUnprocessable()
                ->assertJsonPath('errors.code.0', 'Código incorreto.');
        }

        // Nem o código certo vale depois de 5 erros
        $this->actingAsJwt($user)
            ->postJson('/api/v1/auth/email/verify', ['code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Muitas tentativas. Peça outro código.');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_codigo_vencido_nao_confirma(): void
    {
        $user = $this->unverified();
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code');
        $code = $this->lastCode();

        $this->travel(16)->minutes();

        $this->actingAsJwt($user)
            ->postJson('/api/v1/auth/email/verify', ['code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Este código venceu. Peça outro.');
    }

    public function test_pedir_outro_codigo_espera_um_minuto_e_o_novo_apaga_o_anterior(): void
    {
        $user = $this->unverified();
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code')->assertAccepted();
        $first = $this->lastCode();

        $this->actingAsJwt($user)
            ->postJson('/api/v1/auth/email/code')
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Aguarde um minuto para pedir outro código.');

        $this->travel(61)->seconds();
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code')->assertAccepted();
        $second = $this->lastCode();
        $this->assertSame(1, EmailCode::count());

        if ($first !== $second) {
            $this->actingAsJwt($user)->postJson('/api/v1/auth/email/verify', ['code' => $first])->assertUnprocessable();
        }
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/verify', ['code' => $second])->assertOk();
    }

    public function test_email_ja_confirmado_nao_recebe_codigo(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code')->assertAccepted()->assertJsonPath('user.email_verified', true);
        $this->assertSame([], $this->emails->sent());
    }

    public function test_o_codigo_tem_seis_numeros(): void
    {
        $user = $this->unverified();

        $this->actingAsJwt($user)
            ->postJson('/api/v1/auth/email/verify', ['code' => '12ab56'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'O código tem 6 números.');
    }

    // ---------------------------------------------------------------------
    // Troca de e-mail
    // ---------------------------------------------------------------------

    public function test_trocar_o_email_pede_a_senha_e_so_muda_com_o_codigo_do_email_novo(): void
    {
        $user = $this->unverified();

        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email', ['email' => 'nova@example.com'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', 'Informe a senha atual.');
        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email', ['email' => 'nova@example.com', 'current_password' => 'errada'])
            ->assertUnprocessable();
        $this->assertSame([], $this->emails->sent());

        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email', ['email' => 'nova@example.com', 'current_password' => self::SENHA])
            ->assertAccepted();

        // O código vai para o e-mail novo, e a conta ainda é do antigo
        $this->assertSame('nova@example.com', $this->emails->sent('codigo')[0]->to);
        $this->assertSame('ana@example.com', $user->fresh()->email);

        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email/confirm', ['code' => $this->lastCode()])
            ->assertOk()
            ->assertJsonPath('user.email', 'nova@example.com')
            ->assertJsonPath('user.email_verified', true);
        $this->assertSame('nova@example.com', $user->fresh()->email);
    }

    public function test_nao_troca_para_um_email_de_outra_conta(): void
    {
        $user = $this->unverified();
        User::factory()->create(['email' => 'outra@example.com']);

        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email', ['email' => 'outra@example.com', 'current_password' => self::SENHA])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Este e-mail já está cadastrado.');
    }

    public function test_se_o_email_novo_for_cadastrado_no_caminho_a_troca_e_recusada(): void
    {
        $user = $this->unverified();
        $this->actingAsJwt($user)->postJson('/api/v1/account/email', ['email' => 'nova@example.com', 'current_password' => self::SENHA]);
        User::factory()->create(['email' => 'nova@example.com']);

        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email/confirm', ['code' => $this->lastCode()])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Este e-mail já está cadastrado.');
        $this->assertSame('ana@example.com', $user->fresh()->email);
    }

    public function test_o_codigo_de_confirmar_nao_serve_para_trocar(): void
    {
        $user = $this->unverified();
        $this->actingAsJwt($user)->postJson('/api/v1/auth/email/code');

        $this->actingAsJwt($user)
            ->postJson('/api/v1/account/email/confirm', ['code' => $this->lastCode()])
            ->assertUnprocessable();
        $this->assertSame('ana@example.com', $user->fresh()->email);
    }

    public function test_o_codigo_de_uma_pessoa_nao_vale_para_outra(): void
    {
        $ana = $this->unverified();
        $bruno = User::factory()->unverified()->create();
        $this->actingAsJwt($ana)->postJson('/api/v1/auth/email/code');
        $this->actingAsJwt($bruno)->postJson('/api/v1/auth/email/code');
        $anaCode = (string) $this->emails->sent('codigo')[0]->data['code'];
        $brunoCode = (string) $this->emails->sent('codigo')[1]->data['code'];

        if ($anaCode !== $brunoCode) {
            $this->actingAsJwt($bruno)->postJson('/api/v1/auth/email/verify', ['code' => $anaCode])->assertUnprocessable();
        }
        $this->assertNull($bruno->fresh()->email_verified_at);
    }
}
