<?php

namespace Tests\Feature;

use App\Email\EmailGateway;
use App\Email\RecordingEmailGateway;
use App\Models\User;
use App\Notices\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Resumo diário dos avisos por e-mail (ADR-026): um por pessoa, só com o que
 * ela não viu e que ainda não foi por e-mail; só para e-mail confirmado e
 * para quem não desligou.
 */
class NoticeDigestTest extends TestCase
{
    use RefreshDatabase;

    private RecordingEmailGateway $emails;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emails = new RecordingEmailGateway;
        $this->app->instance(EmailGateway::class, $this->emails);
    }

    public function test_um_email_por_pessoa_com_o_que_ela_nao_viu_e_uma_vez_so(): void
    {
        $ana = User::factory()->create(['email' => 'ana@example.com']);
        Notifier::notify($ana, 'convite', 'Bruno convidou você para o projeto Reforma.', '/avisos');
        Notifier::notify($ana, 'convite_aceito', 'Caio entrou no projeto Horta.', '/projetos/1');
        $lido = Notifier::notify($ana, 'convite', 'Já visto.');
        $lido->update(['read_at' => now()]);

        $this->artisan('rumo:resumo-avisos')->assertSuccessful();

        $sent = $this->emails->sent('resumo-avisos');
        $this->assertCount(1, $sent);
        $this->assertSame('ana@example.com', $sent[0]->to);
        $this->assertSame('Você tem 2 avisos no Rumo', $sent[0]->subject);
        $this->assertEqualsCanonicalizing(
            ['Bruno convidou você para o projeto Reforma.', 'Caio entrou no projeto Horta.'],
            $sent[0]->data['texts'],
        );
        $this->assertSame(config('app.front_url').'/avisos', $sent[0]->data['link']);

        $this->artisan('rumo:resumo-avisos')->assertSuccessful();
        $this->assertCount(1, $this->emails->sent('resumo-avisos'));
    }

    public function test_nao_manda_para_email_nao_confirmado_nem_para_quem_desligou(): void
    {
        $semConfirmar = User::factory()->unverified()->create();
        $desligou = User::factory()->create(['notice_digest' => false]);
        Notifier::notify($semConfirmar, 'convite', 'Um aviso.');
        Notifier::notify($desligou, 'convite', 'Outro aviso.');

        $this->artisan('rumo:resumo-avisos')->assertSuccessful();

        $this->assertCount(0, $this->emails->sent('resumo-avisos'));
    }

    public function test_a_pessoa_liga_e_desliga_o_resumo(): void
    {
        $ana = User::factory()->create();

        $this->actingAsJwt($ana)->getJson('/api/v1/settings/notices')->assertExactJson(['digest' => true]);
        $this->actingAsJwt($ana)->putJson('/api/v1/settings/notices', ['digest' => false])->assertExactJson(['digest' => false]);
        $this->assertFalse($ana->fresh()->notice_digest);
    }
}
