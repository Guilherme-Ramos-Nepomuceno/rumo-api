<?php

namespace App\Email;

/**
 * Gravador para testes (ADR-020): guarda o que seria enviado, sem enviar.
 * Num teste: $emails = new RecordingEmailGateway; $this->app->instance(EmailGateway::class, $emails).
 */
final class RecordingEmailGateway implements EmailGateway
{
    /** @var list<OutgoingEmail> */
    private array $sent = [];

    public function send(OutgoingEmail $email): void
    {
        $this->sent[] = $email;
    }

    /** @return list<OutgoingEmail> Os enviados, de um tipo ou todos. */
    public function sent(?string $kind = null): array
    {
        return array_values(array_filter($this->sent, fn (OutgoingEmail $e) => $kind === null || $e->kind === $kind));
    }
}
