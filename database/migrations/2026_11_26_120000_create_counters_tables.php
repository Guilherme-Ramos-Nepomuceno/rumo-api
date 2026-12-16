<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ADR-013: contadores no Início (água, leitura e os que a pessoa criar). O que
// é quantidade do dia deixa de ser categoria. Cada toque é uma linha em
// counter_entries, para somar de forma atômica e desfazer o último.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('counters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            // water, reading ou custom
            $table->string('kind', 12);
            $table->string('label', 60);
            // ml, pages, time (segundos) ou count; nulo até configurar
            $table->string('measure', 8)->nullable();
            // Nome da unidade em "count" (passos, comprimidos)
            $table->string('unit_label', 30)->nullable();
            // Quanto cada toque soma, na unidade guardada (ml, páginas, segundos, unidades)
            $table->unsignedInteger('step')->nullable();
            // Meta do dia; nula enquanto a pessoa não configurou
            $table->unsignedInteger('daily_goal')->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'kind']);
        });

        Schema::create('counter_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('counter_id')->constrained()->cascadeOnDelete();
            // O dia da pessoa, sem fuso (como energy_checkins.date)
            $table->date('date');
            // Negativo desfaz: o total do dia nunca fica abaixo de zero
            $table->integer('amount');
            $table->timestamps();

            $table->index(['counter_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counter_entries');
        Schema::dropIfExists('counters');
    }
};
