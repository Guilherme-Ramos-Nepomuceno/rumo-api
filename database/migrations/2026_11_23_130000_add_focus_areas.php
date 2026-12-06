<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Áreas de foco (ADR-009, PRD-001 fase 3).
 *
 * - users.focus_areas: lista ordenada de áreas; nula ou vazia vale como Geral.
 * - users.onboarded_at: quando a pessoa escolheu (ou pulou) a primeira área.
 *   Contas que já existiam ficam marcadas: entram como Geral, sem a primeira tela.
 * - Campos por área (R3.5): entregável e destinatário (Trabalho), etiquetas (Estudo:
 *   a matéria), séries, repetições e carga nas subtarefas (Saúde: exercícios).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('focus_areas')->nullable();
            $table->timestamp('onboarded_at')->nullable();
        });

        DB::table('users')->whereNull('onboarded_at')->update(['onboarded_at' => now()]);

        Schema::table('tasks', function (Blueprint $table) {
            $table->string('deliverable', 255)->nullable();
            $table->string('recipient_name', 120)->nullable();
            $table->string('recipient_email', 255)->nullable();
            $table->json('tags')->nullable();
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('sets')->nullable();
            $table->unsignedSmallInteger('reps')->nullable();
            $table->string('load', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn(['sets', 'reps', 'load']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['deliverable', 'recipient_name', 'recipient_email', 'tags']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['focus_areas', 'onboarded_at']);
        });
    }
};
