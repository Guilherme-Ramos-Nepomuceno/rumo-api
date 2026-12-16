<?php

namespace App\Notices;

use App\Models\Notice;
use App\Models\User;
use InvalidArgumentException;

/**
 * A única porta dos avisos do sino (ADR-026). Convite, tarefa recebida,
 * menção e bastão liberado chegam por aqui, cada um com o seu `kind`. O link
 * é sempre um caminho do próprio app, para o aviso nunca levar para fora.
 */
final class Notifier
{
    public static function notify(User $to, string $kind, string $text, ?string $link = null): Notice
    {
        if ($link !== null && (! str_starts_with($link, '/') || str_starts_with($link, '//'))) {
            throw new InvalidArgumentException("O link do aviso precisa ser um caminho do app: {$link}");
        }

        return Notice::create([
            'user_id' => $to->id,
            'kind' => $kind,
            'text' => mb_substr($text, 0, 255),
            'link' => $link,
        ]);
    }
}
