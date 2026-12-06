<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dias que contam na sequência do Início (PRD-002, seção 5): "weekdays"
 * (segunda a sexta), "mon_sat" ou "all". Vazio segue o padrão das áreas de
 * foco: segunda a sexta para quem escolheu só Trabalho, todos os dias para os demais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('streak_days', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('streak_days');
        });
    }
};
