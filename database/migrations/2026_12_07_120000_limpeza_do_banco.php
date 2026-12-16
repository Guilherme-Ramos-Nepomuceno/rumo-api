<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Limpeza do banco: apaga o que a rotina leve (ADR-016) e a ADR-019 tiraram do
 * app e o código já não lia nem gravava. Saem a Estamina e os check-ins de
 * físico e mental, a nota lembrada, o funil do hábito, as notas esperadas, a
 * satisfação, a quantidade na tarefa, os campos por área e a estimativa em três
 * pontos da etapa. A tarefa deixa de apontar para um hábito: antes, a tarefa
 * antiga de hábito deixa de ser periódica, para nunca gerar outra ocorrência.
 *
 * Os dados apagados não voltam: o down() recria só a estrutura, vazia.
 */
return new class extends Migration
{
    private const TASK_COLUMNS = [
        'expected_difficulty', 'expected_satisfaction', 'actual_satisfaction',
        'quantity_target', 'quantity_unit', 'quantity_done',
        'deliverable', 'recipient_name', 'recipient_email', 'tags',
    ];

    private const SUBTASK_COLUMNS = ['sets', 'reps', 'load', 'optimistic_time', 'pessimistic_time'];

    private const USER_COLUMNS = ['rating_preference', 'estimate_untimed', 'rate_satisfaction'];

    private const HABIT_COLUMNS = [
        'identity_statement', 'stage', 'rupture_note', 'importance', 'confidence',
        'com_b_gap', 'wish', 'outcome', 'obstacle', 'temptation_bundle',
        'mental_effort', 'physical_effort', 'graduated_at', 'revisit_on',
        'needs_smaller', 'suggest_downgrade', 'friction_plan', 'immediate_reward',
    ];

    private const CHECKIN_COLUMNS = ['expected_satisfaction', 'actual_satisfaction', 'rating_source'];

    public function up(): void
    {
        Schema::dropIfExists('automaticity_assessments');
        Schema::dropIfExists('energy_checkins');
        Schema::dropIfExists('rating_memories');
        Schema::dropIfExists('stamina_settings');

        DB::table('tasks')->whereNotNull('habit_id')->update(['is_periodic' => false]);
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('habit_id');
        });
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(self::TASK_COLUMNS);
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn(self::SUBTASK_COLUMNS);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(self::USER_COLUMNS);
        });

        Schema::table('habits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('anchor_habit_id');
        });
        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn(self::HABIT_COLUMNS);
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->dropColumn(self::CHECKIN_COLUMNS);
        });
    }

    /** Volta só a estrutura, para as migrações anteriores poderem ser desfeitas. */
    public function down(): void
    {
        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->unsignedTinyInteger('expected_satisfaction')->nullable();
            $table->unsignedTinyInteger('actual_satisfaction')->nullable();
            $table->string('rating_source', 10)->nullable();
        });

        Schema::table('habits', function (Blueprint $table) {
            $table->string('identity_statement', 255)->nullable();
            $table->string('stage', 16)->default('acting');
            $table->text('rupture_note')->nullable();
            $table->unsignedTinyInteger('importance')->nullable();
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->string('com_b_gap', 16)->nullable();
            $table->text('wish')->nullable();
            $table->text('outcome')->nullable();
            $table->text('obstacle')->nullable();
            $table->string('temptation_bundle', 255)->nullable();
            $table->unsignedTinyInteger('mental_effort')->nullable();
            $table->unsignedTinyInteger('physical_effort')->nullable();
            $table->timestamp('graduated_at')->nullable();
            $table->date('revisit_on')->nullable();
            $table->boolean('needs_smaller')->default(false);
            $table->boolean('suggest_downgrade')->default(false);
            $table->string('friction_plan', 500)->nullable();
            $table->string('immediate_reward', 500)->nullable();
        });
        Schema::table('habits', function (Blueprint $table) {
            $table->foreignUuid('anchor_habit_id')->nullable()->constrained('habits')->onDelete('set null');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('rating_preference', 10)->default('always');
            $table->boolean('estimate_untimed')->default(true);
            $table->boolean('rate_satisfaction')->default(true);
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('sets')->nullable();
            $table->unsignedSmallInteger('reps')->nullable();
            $table->string('load', 32)->nullable();
            $table->unsignedInteger('optimistic_time')->nullable();
            $table->unsignedInteger('pessimistic_time')->nullable();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->string('expected_difficulty', 16)->nullable();
            $table->unsignedTinyInteger('expected_satisfaction')->nullable();
            $table->unsignedTinyInteger('actual_satisfaction')->nullable();
            $table->decimal('quantity_target', 10, 2)->nullable();
            $table->string('quantity_unit', 24)->nullable();
            $table->decimal('quantity_done', 10, 2)->default(0);
            $table->string('deliverable', 255)->nullable();
            $table->string('recipient_name', 120)->nullable();
            $table->string('recipient_email', 255)->nullable();
            $table->json('tags')->nullable();
            $table->foreignUuid('habit_id')->nullable()->constrained('habits')->onDelete('set null');
        });

        Schema::create('stamina_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->onDelete('cascade');
            $table->decimal('weight_mental', 4, 2)->default(0.70);
            $table->decimal('weight_physical', 4, 2)->default(0.20);
            $table->decimal('zone_folga_max', 4, 2)->default(0.60);
            $table->decimal('zone_sobrecarga_min', 4, 2)->default(0.85);
            $table->timestamps();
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

        Schema::create('energy_checkins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');
            $table->date('date');
            $table->string('period', 2);
            $table->unsignedTinyInteger('physical');
            $table->unsignedTinyInteger('mental');
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'date', 'period']);
        });

        Schema::create('automaticity_assessments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('habit_id')->constrained('habits')->onDelete('cascade');
            $table->date('date');
            $table->unsignedTinyInteger('q1');
            $table->unsignedTinyInteger('q2');
            $table->unsignedTinyInteger('q3');
            $table->unsignedTinyInteger('q4');
            $table->decimal('score', 3, 2);
            $table->timestamps();
            $table->unique(['habit_id', 'date']);
        });
    }
};
