<?php

namespace App\Email;

use InvalidArgumentException;

/**
 * Um e-mail a enviar, sem saber por onde ele vai sair (ADR-020).
 *
 * - `kind` é o tipo do e-mail (teste, codigo, convite...). Vira etiqueta no
 *   provedor e serve para os testes procurarem o que foi enviado.
 * - `view` é um modelo em resources/views/emails, sem o prefixo "emails.".
 */
final class OutgoingEmail
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $view,
        public readonly array $data = [],
        public readonly string $kind = 'geral',
    ) {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("Destinatário inválido: {$to}");
        }
        if (trim($subject) === '') {
            throw new InvalidArgumentException('O e-mail precisa de assunto.');
        }
    }
}
