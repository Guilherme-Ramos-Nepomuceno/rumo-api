<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tarefa com cronômetro "em andamento" sem active_started_at não tem de onde
 * contar: o front recomeçava do zero a cada recarga. Não dá para saber quando
 * ela começou, então vai para "em pausa", com o tempo acumulado preservado.
 * Tarefa sem tempo em andamento fica como está (não tem cronômetro).
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('tasks')
            ->where('status', 'in-progress')
            ->where('tracks_time', true)
            ->whereNull('active_started_at')
            ->update(['status' => 'paused']);
    }

    public function down(): void
    {
        // Sem volta: não há como saber quais estavam em andamento.
    }
};
