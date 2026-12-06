<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Série de uma tarefa periódica (PRD-002, seção 5): todas as ocorrências
 * levam o id da primeira, para a sequência de cada atividade recorrente ser
 * contada sobre as ocorrências dela.
 *
 * As ocorrências antigas não tinham ligação entre si. A série é reconstruída
 * pelo que a recorrência copia: mesma pessoa, título e intervalo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->uuid('series_id')->nullable()->index();
        });

        DB::table('tasks')
            ->where('is_periodic', true)
            ->orderBy('start_date')
            ->orderBy('created_at')
            ->get(['id', 'user_id', 'title', 'periodic_unit', 'periodic_value'])
            ->groupBy(fn ($t) => implode('|', [$t->user_id, $t->title, $t->periodic_unit, $t->periodic_value]))
            ->each(function ($occurrences) {
                DB::table('tasks')
                    ->whereIn('id', $occurrences->pluck('id'))
                    ->update(['series_id' => $occurrences->first()->id]);
            });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropIndex(['series_id']);
            $table->dropColumn('series_id');
        });
    }
};
