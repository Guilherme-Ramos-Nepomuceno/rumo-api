<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\JwtService;
use Closure;
use Illuminate\Http\Request;

class JwtAuthenticate
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken() ?? $request->cookie('token');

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
     * Apaga o cookie junto com o 401: o front não consegue removê-lo (é
     * HttpOnly) e, sem isso, um token revogado ficaria preso no navegador.
     */
    private function unauthenticated()
    {
        return response()->json(['message' => 'Unauthenticated.'], 401)->withoutCookie('token');
    }
}
