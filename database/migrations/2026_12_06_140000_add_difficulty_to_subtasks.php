<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dificuldade da etapa (ADR-019): opcional, dada ao concluir a tarefa, na mesma
 * escala da dificuldade da tarefa. A satisfação saiu do app, mas as colunas
 * dela (tasks.actual_satisfaction, habit_checkins.actual_satisfaction e
 * users.rate_satisfaction) ficam no banco, sem leitura, como as notas
 * esperadas do PRD-004.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->string('difficulty', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn('difficulty');
        });
    }
};
