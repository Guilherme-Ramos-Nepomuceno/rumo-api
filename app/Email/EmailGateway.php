<?php

namespace App\Email;

/**
 * Porta de saída de e-mail (ADR-020). O código do Rumo só conhece esta
 * interface: quem manda um convite ou um código monta um OutgoingEmail e
 * chama send(). Como o e-mail sai (Mailpit no local, log no Render hoje, um
 * provedor de verdade depois) é decidido no AppServiceProvider e na
 * configuração, nunca em quem envia.
 *
 * Regra: nada fora de App\Email chama Mail:: direto.
 */
interface EmailGateway
{
    public function send(OutgoingEmail $email): void;
}
