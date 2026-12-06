<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            // Meta semanal (1..6 = N vezes por semana; null/7 = diário)
            $table->unsignedTinyInteger('weekly_target')->nullable()->after('quantity_unit');
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            // Segundos cronometrados em hábitos do tipo Tempo (PRD-002, seção 10)
            $table->unsignedInteger('elapsed_seconds')->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn('weekly_target');
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->dropColumn('elapsed_seconds');
        });
    }
};
