<?php

namespace App\Console\Commands;

use App\Email\EmailGateway;
use App\Email\OutgoingEmail;
use Illuminate\Console\Command;

/**
 * Manda um e-mail de teste pela porta de e-mail (ADR-020). No Docker local, ele
 * aparece no Mailpit (http://localhost:8025); com MAIL_MAILER=log, no log.
 */
class SendTestEmail extends Command
{
    protected $signature = 'rumo:email-teste {para : E-mail de destino}';

    protected $description = 'Envia um e-mail de teste pela porta de e-mail do Rumo';

    public function handle(EmailGateway $emails): int
    {
        $para = (string) $this->argument('para');
        if (filter_var($para, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("E-mail inválido: {$para}");

            return self::INVALID;
        }

        $emails->send(new OutgoingEmail(
            to: $para,
            subject: 'Teste de e-mail do Rumo',
            view: 'teste',
            data: ['enviadoEm' => now()->format('d/m/Y H:i')],
            kind: 'teste',
        ));

        $this->info("Enviado para {$para} pelo mailer \"".config('mail.default').'".');

        return self::SUCCESS;
    }
}
