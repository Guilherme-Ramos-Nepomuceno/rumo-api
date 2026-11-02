<?php

namespace App\Services;

use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

class JwtService
{
    /**
     * @param  int  $version  token_version do usuário no momento da emissão
     */
    public function encode(string $userId, int $version = 0): string
    {
        $now = time();
        return JWT::encode(
            [
                'id'  => $userId,
                'jti' => (string) Str::uuid(),
                'ver' => $version,
                'iat' => $now,
                'exp' => $now + config('jwt.ttl'),
            ],
            config('jwt.secret'),
            'HS256'
        );
    }

    /**
     * Cookie de sessão com um token novo. O token vai só no cookie HttpOnly —
     * nunca no corpo da resposta — para que nenhum JavaScript (nem um XSS)
     * consiga lê-lo.
     */
    public function sessionCookie(User $user): Cookie
    {
        return cookie('token', $this->encode($user->id, $user->token_version),
            intdiv(config('jwt.ttl'), 60), '/', null,
            config('app.env') === 'production', true, false, 'lax');
    }

    public function decode(string $token): object
    {
        return JWT::decode($token, new Key(config('jwt.secret'), 'HS256'));
    }

    /**
     * Invalida o token (logout). O jti fica na lista de revogados só até o
     * token expirar — depois disso o próprio exp já o rejeita.
     */
    public function revoke(object $payload): void
    {
        if (empty($payload->jti)) {
            return;
        }

        $ttl = max(($payload->exp ?? 0) - time(), 1);
        Cache::put($this->revokedKey($payload->jti), true, $ttl);
    }

    /**
     * Tokens sem jti (emitidos antes da revogação existir) também são recusados.
     */
    public function isRevoked(object $payload): bool
    {
        return empty($payload->jti) || Cache::has($this->revokedKey($payload->jti));
    }

    private function revokedKey(string $jti): string
    {
        return "jwt:revoked:{$jti}";
    }
}
