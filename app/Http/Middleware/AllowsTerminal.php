<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Marca a rota que o token do terminal pode chamar (ADR-030). Não faz nada
 * sozinha: quem confere a marca é o JwtAuthenticate. Rota sem a marca recusa
 * o token do terminal com 403, então o que não está na lista fica de fora.
 */
class AllowsTerminal
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }
}
