<?php

namespace App\Console\Commands;

use App\Work\Batons;
use Illuminate\Console\Command;

/**
 * Bastão guardado e parado há 24 horas, em projeto com mais gente, fica livre
 * para outra pessoa continuar; quem o tinha recebe um aviso (ADR-027).
 * Agendado em routes/console.php.
 */
class ReleaseIdleBatons extends Command
{
    protected $signature = 'rumo:liberar-bastoes';

    protected $description = 'Libera os bastões guardados e parados há mais de 24 horas';

    public function handle(): int
    {
        $released = Batons::releaseIdle();
        $this->info("Bastões liberados: {$released}");

        return self::SUCCESS;
    }
}
