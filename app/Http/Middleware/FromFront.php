<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Rota que só o navegador usa, pelo proxy do front (ADR-001): login,
 * cadastro, link público e prévia do convite. Sem o segredo do proxy, o
 * pedido veio direto na API e é recusado; assim o limite por IP dessas
 * rotas sempre usa o IP que o front repassa, e não o X-Forwarded-For, que
 * quem chama direto escreve como quiser (ADR-022).
 *
 * Sem segredo configurado, só fora de produção (desenvolvimento e testes).
 */
class FromFront
{
    public function handle(Request $request, Closure $next)
    {
        $secret = (string) config('services.front_proxy.secret');

        if ($secret === '') {
            if (app()->isProduction()) {
                return response()->json(['message' => 'A API está sem FRONT_PROXY_SECRET.'], 503);
            }

            return $next($request);
        }

        if (! hash_equals($secret, (string) $request->header('X-Rumo-Proxy-Secret'))) {
            return response()->json(['message' => 'Use o Rumo pelo navegador.'], 403);
        }

        return $next($request);
    }
}
