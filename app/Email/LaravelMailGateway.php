<?php

namespace App\Email;

use App\Mail\TransactionalMail;
use Illuminate\Support\Facades\Mail;

/**
 * Adaptador da porta de e-mail para o Mail do Laravel (ADR-020). O mailer vem
 * de MAIL_MAILER: "smtp" no Docker local (Mailpit), "log" no Render enquanto
 * não há provedor, e no futuro o do provedor escolhido (por exemplo "resend",
 * que o Laravel já traz). Trocar de provedor é trocar a configuração; só um
 * provedor que o Laravel não conhece pede outro adaptador.
 */
final class LaravelMailGateway implements EmailGateway
{
    public function __construct(private readonly ?string $mailer = null) {}

    public function send(OutgoingEmail $email): void
    {
        Mail::mailer($this->mailer)->to($email->to)->send(new TransactionalMail($email));
    }
}
