<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;

/**
 * Cria o schema do banco de testes (sqlite em memória) a cada teste.
 *
 * Por que não usar RefreshDatabase direto: a migration
 * 2024_01_01_000001_make_task_dates_nullable altera a tabela `tasks`, mas pela
 * ordem dos nomes roda ANTES de 2026_04_21_142700_create_rumo_tables, que cria
 * essa tabela. Um `migrate` do zero falha (ver MigrationsTest). Aqui as
 * migrations rodam em duas etapas: todas as outras primeiro e as "fora de
 * ordem" depois, chegando ao mesmo schema final de um banco já existente.
 *
 * Quando a ordem das migrations for corrigida, este trait pode ser trocado por
 * Illuminate\Foundation\Testing\RefreshDatabase.
 */
trait RefreshDatabaseInDependencyOrder
{
    /**
     * Migrations que dependem de tabelas criadas por migrations posteriores.
     */
    protected array $outOfOrderMigrations = [
        '2024_01_01_000001_make_task_dates_nullable.php',
    ];

    protected function setUpRefreshDatabaseInDependencyOrder(): void
    {
        $all = glob(database_path('migrations/*.php'));

        $deferred = array_values(array_filter(
            $all,
            fn (string $file) => in_array(basename($file), $this->outOfOrderMigrations, true)
        ));
        $regular = array_values(array_diff($all, $deferred));

        $this->runMigrations($regular);

        if ($deferred !== []) {
            $this->runMigrations($deferred);
        }
    }

    private function runMigrations(array $paths): void
    {
        $exitCode = Artisan::call('migrate', [
            '--path' => $paths,
            '--realpath' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode, 'Falha ao migrar o banco de testes: '.Artisan::output());
    }
}
