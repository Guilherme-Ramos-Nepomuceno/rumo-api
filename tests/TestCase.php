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

    /**
     * Trava de segurança: os traits (RefreshDatabase) só rodam com SQLite em
     * memória. Se a configuração apontar para outro banco (ex.: o PostgreSQL
     * do docker-compose), o teste para aqui, antes de apagar qualquer dado.
     */
    protected function setUpTraits()
    {
        $default = config('database.default');
        $database = config("database.connections.{$default}.database");

        if ($default !== 'sqlite' || $database !== ':memory:') {
            throw new \RuntimeException(
                "Testes recusados: banco '{$default}' ({$database}). Eles só rodam em SQLite em memória, para não apagar o banco de desenvolvimento."
            );
        }

        return parent::setUpTraits();
    }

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
