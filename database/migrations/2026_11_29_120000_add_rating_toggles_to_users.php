<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avaliações opcionais (PRD-002, fase 2): a pessoa escolhe se avalia a
 * dificuldade e a satisfação. Ligadas por padrão (o comportamento de antes).
 * Desligar só esconde no app; as notas já gravadas continuam nas tarefas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('rate_difficulty')->default(true);
            $table->boolean('rate_satisfaction')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['rate_difficulty', 'rate_satisfaction']);
        });
    }
};
