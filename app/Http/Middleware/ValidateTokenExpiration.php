<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Laravel\Sanctum\PersonalAccessToken;

class ValidateTokenExpiration
{
    /**
     * Handle an incoming request.
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tokenString = $request->bearerToken() ?? $request->cookie('auth_token');

        if ($tokenString) {
            $token = PersonalAccessToken::findToken($tokenString);

            if ($token) {
                $lastUsed = $token->last_used_at ?? $token->created_at;
                
                // Regra: Estritamente 30 dias (720 horas)
                if ($lastUsed->diffInHours(now()) > 720) {
                    $token->delete(); // Invalida o token
                    return response()->json([
                        'message' => 'Token Expired (24h limit reached)',
                        'error' => 'unauthorized'
                    ], 401);
                }

                // Atualiza o last_used_at para renovar a janela de atividade
                $token->forceFill(['last_used_at' => now()])->save();
            }
        }

        return $next($request);
    }
}
