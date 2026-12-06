<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dias da semana de uma tarefa semanal (ex.: segunda e domingo), de 0
 * (domingo) a 6 (sábado). Vazio repete no mesmo dia da semana, como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->json('periodic_weekdays')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('periodic_weekdays');
        });
    }
};
