<?php

namespace App\Llm;

use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * O que uma falha de provedor de IA pode deixar no log: o tipo do erro e o status
 * HTTP, nunca a mensagem. A mensagem de uma chamada que falhou pode trazer a URL,
 * os cabeçalhos ou o corpo da requisição, e com eles a chave da pessoa
 * (o cURL, por exemplo, põe a URL inteira no erro de rede).
 */
final class LlmFailure
{
    /** @return array{error: class-string<Throwable>, status: int|null} */
    public static function logContext(Throwable $e): array
    {
        return [
            'error' => $e::class,
            'status' => $e instanceof RequestException ? $e->response->status() : null,
        ];
    }
}
