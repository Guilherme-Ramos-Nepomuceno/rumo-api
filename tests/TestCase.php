<?php

namespace Tests;

use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Segredo JWT usado apenas na suíte de testes (não é o segredo real).
     */
    protected const TEST_JWT_SECRET = 'segredo-apenas-para-testes-0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => self::TEST_JWT_SECRET]);
    }

    /**
     * Autentica as próximas requisições com um JWT real do usuário, usando o
     * mesmo mecanismo do app (middleware jwt.auth + header Authorization).
     */
    protected function actingAsJwt(User $user): static
    {
        return $this->withToken(app(JwtService::class)->encode($user->id));
    }
}
