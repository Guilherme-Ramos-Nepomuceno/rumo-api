<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\JwtService;
use App\Terminal\Terminal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

class JwtAuthenticate
{
    public function handle(Request $request, Closure $next)
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null && str_starts_with($bearer, Terminal::PREFIX)) {
            return $this->terminal($request, $next, $bearer);
        }

        $token = $bearer ?? $request->cookie('token');

        if (! $token) {
            return $this->unauthenticated();
        }

        try {
            $jwt = app(JwtService::class);
            $payload = $jwt->decode($token);

            if ($jwt->isRevoked($payload)) {
                return $this->unauthenticated();
            }

            $user = User::findOrFail($payload->id);

            // Token emitido antes de "sair de todos os dispositivos" ou da troca de senha
            if ((int) ($payload->ver ?? -1) !== $user->token_version) {
                return $this->unauthenticated();
            }

            auth()->setUser($user);
            // Disponível para o logout revogar este token
            $request->attributes->set('jwt_payload', $payload);
        } catch (\Exception) {
            return $this->unauthenticated();
        }

        return $next($request);
    }

    /**
     * Token pessoal do terminal (ADR-030): só no cabeçalho, nunca vindo do
     * navegador, só nas rotas marcadas com `terminal` e, se for só de
     * leitura, só em GET. Revogado ou parado há muito tempo: 401.
     */
    private function terminal(Request $request, Closure $next, string $plain)
    {
        if (Terminal::fromBrowser($request)) {
            return $this->unauthenticated('O token do terminal não vale no navegador.');
        }

        $token = Terminal::find($plain);
        if (! $token) {
            return $this->unauthenticated();
        }

        $route = $request->route();
        $middleware = $route instanceof Route ? $route->gatherMiddleware() : [];
        if (! in_array('terminal', $middleware, true)) {
            return response()->json(['message' => 'Isto não se faz pelo terminal. Abra o Rumo no navegador.'], 403);
        }
        // Sair (rumo logout) vale até para o token só de leitura
        if (! $token->canWrite() && ! $request->isMethodSafe() && ! $request->routeIs('terminal.logout')) {
            return response()->json(['message' => 'Este token é só de leitura.'], 403);
        }

        /** @var User $user */
        $user = $token->user;
        auth()->setUser($user);
        Terminal::enter($request, $token);

        return $next($request);
    }

    /**
     * Apaga o cookie junto com o 401: o front não consegue removê-lo (é
     * HttpOnly) e, sem isso, um token revogado ficaria preso no navegador.
     */
    private function unauthenticated(string $message = 'Unauthenticated.')
    {
        return response()->json(['message' => $message], 401)->withoutCookie('token');
    }
}
