<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avaliação opcional ao concluir (PRD-001, fase 1).
 *
 * - rating_source diz de onde veio a nota: asked (a pessoa marcou) ou default (valor lembrado). Nulo = sem nota.
 * - users.rating_preference: always, sometimes (a cada 3 conclusões) ou never.
 * - rating_memories guarda, por atividade, a sequência de notas iguais, o valor lembrado e o par recusado.
 *   A regra fica no front (lib/rating-memory.ts); a API só guarda o estado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('rating_source', 10)->nullable()->after('actual_satisfaction');
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->string('rating_source', 10)->nullable()->after('actual_satisfaction');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('rating_preference', 10)->default('always');
        });

        Schema::create('rating_memories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');
            $table->string('activity_key', 191);
            $table->string('streak_difficulty', 10)->nullable();
            $table->unsignedTinyInteger('streak_satisfaction')->nullable();
            $table->unsignedSmallInteger('streak_count')->default(0);
            $table->unsignedSmallInteger('completions_since_ask')->default(0);
            $table->string('default_difficulty', 10)->nullable();
            $table->unsignedTinyInteger('default_satisfaction')->nullable();
            $table->string('declined_difficulty', 10)->nullable();
            $table->unsignedTinyInteger('declined_satisfaction')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'activity_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rating_memories');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('rating_preference');
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->dropColumn('rating_source');
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('rating_source');
        });
    }
};
