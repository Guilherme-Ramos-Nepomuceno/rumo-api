<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class JwtService
{
    public function encode(string $userId): string
    {
        $now = time();
        return JWT::encode(
            ['id' => $userId, 'exp' => $now + config('jwt.ttl')],
            config('jwt.secret'),
            'HS256'
        );
    }

    public function decode(string $token): object
    {
        return JWT::decode($token, new Key(config('jwt.secret'), 'HS256'));
    }
}
