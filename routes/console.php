<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Resumo diário dos avisos por e-mail (ADR-026). Precisa de quem rode o
// agendador uma vez por minuto (php artisan schedule:run): no Render, um Cron Job
Schedule::command('rumo:resumo-avisos')->dailyAt('08:00')->timezone('America/Sao_Paulo');

// Bastão guardado e parado há 24 horas fica livre, com aviso (ADR-027)
Schedule::command('rumo:liberar-bastoes')->hourly();
