<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro com ou sem tempo, e quantidade (PRD-001, fase 2; ADR-010).
 *
 * - tracks_time: a pessoa anota tempo (cronômetro e estimativa) ou não.
 * - quantity_target / quantity_unit / quantity_done: meta do dia ("8 copos") e o quanto já foi feito.
 * - habits.quantity_unit: hábito medido em quantidade; as versões mínima, padrão e completa viram números.
 * - habit_checkins.quantity: o total do dia.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('tracks_time')->default(true);
            $table->decimal('quantity_target', 10, 2)->nullable();
            $table->string('quantity_unit', 24)->nullable();
            $table->decimal('quantity_done', 10, 2)->default(0);
        });

        Schema::table('habits', function (Blueprint $table) {
            $table->boolean('tracks_time')->default(true);
            $table->string('quantity_unit', 24)->nullable();
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->decimal('quantity', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });

        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn(['tracks_time', 'quantity_unit']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['tracks_time', 'quantity_target', 'quantity_unit', 'quantity_done']);
        });
    }
};
