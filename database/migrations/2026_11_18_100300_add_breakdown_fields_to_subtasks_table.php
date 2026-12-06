<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            // Critério de pronto da subtarefa (fase 4a)
            $table->string('done_criteria', 500)->nullable();
            // Estimativa em três pontos (PERT). estimated_time continua sendo a estimativa rápida, em minutos
            $table->unsignedInteger('optimistic_time')->nullable();
            $table->unsignedInteger('pessimistic_time')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn(['done_criteria', 'optimistic_time', 'pessimistic_time']);
        });
    }
};
