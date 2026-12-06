<?php

namespace Tests\Feature;

use App\Email\EmailGateway;
use App\Email\LaravelMailGateway;
use App\Email\OutgoingEmail;
use App\Email\RecordingEmailGateway;
use App\Mail\TransactionalMail;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Porta de e-mail (ADR-020): o código envia por EmailGateway, e o mailer da
 * configuração decide por onde sai (Mailpit no local, log no Render, um
 * provedor depois).
 */
class EmailGatewayTest extends TestCase
{
    private function teste(string $para = 'ana@exemplo.com'): OutgoingEmail
    {
        return new OutgoingEmail(to: $para, subject: 'Oi', view: 'teste', data: ['enviadoEm' => '06/12/2026 10:00'], kind: 'teste');
    }

    public function test_a_porta_usa_o_mail_do_laravel(): void
    {
        $this->assertInstanceOf(LaravelMailGateway::class, $this->app->make(EmailGateway::class));
    }

    public function test_envia_pelo_mailer_configurado_com_assunto_e_tipo(): void
    {
        Mail::fake();

        $this->app->make(EmailGateway::class)->send($this->teste());

        Mail::assertSent(TransactionalMail::class, function (TransactionalMail $mail) {
            return $mail->hasTo('ana@exemplo.com')
                && $mail->envelope()->subject === 'Oi'
                && $mail->envelope()->tags === ['teste'];
        });
    }

    public function test_o_modelo_vem_de_resources_views_emails(): void
    {
        $html = (new TransactionalMail($this->teste()))->render();

        $this->assertStringContainsString('Este é um e-mail de teste do Rumo.', $html);
        $this->assertStringContainsString('06/12/2026 10:00', $html);
    }

    public function test_destinatario_invalido_nem_sai(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OutgoingEmail(to: 'ana', subject: 'Oi', view: 'teste');
    }

    public function test_sem_assunto_nem_sai(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OutgoingEmail(to: 'ana@exemplo.com', subject: '  ', view: 'teste');
    }

    public function test_comando_de_teste_envia_pela_porta(): void
    {
        $emails = new RecordingEmailGateway();
        $this->app->instance(EmailGateway::class, $emails);

        $this->artisan('rumo:email-teste', ['para' => 'ana@exemplo.com'])->assertSuccessful();

        $this->assertCount(1, $emails->sent('teste'));
        $this->assertSame('ana@exemplo.com', $emails->sent('teste')[0]->to);
        $this->assertSame([], $emails->sent('convite'));
    }

    public function test_comando_de_teste_recusa_email_invalido(): void
    {
        $emails = new RecordingEmailGateway();
        $this->app->instance(EmailGateway::class, $emails);

        $this->artisan('rumo:email-teste', ['para' => 'nao-e-email'])->assertFailed();

        $this->assertSame([], $emails->sent());
    }
}
