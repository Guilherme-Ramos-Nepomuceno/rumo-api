<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sai o hábito de largar (ADR-011, substituída pela ADR-018): todo hábito é de
 * construir. Os hábitos de largar, os check-ins deles (dia sem e deslize) e os
 * links de semana são apagados, e saem as colunas que só eles usavam e o
 * inventário de hábitos. Ficam as colunas de construir da mesma migração
 * (environment_cue, friction_plan e immediate_reward).
 */
return new class extends Migration
{
    private const VERSIONS = ['min', 'std', 'full', 'skip'];

    private const HABIT_COLUMNS = [
        'direction', 'cue_time', 'cue_place', 'cue_people', 'cue_emotion',
        'reframe_cost', 'reframe_gain', 'commitment_device', 'replacement',
        'partner_name', 'partner_email', 'habit_contract',
    ];

    private const CHECKIN_COLUMNS = ['cue_period', 'cue_place', 'cue_people', 'cue_emotion', 'note'];

    public function up(): void
    {
        $quit = DB::table('habits')->where('direction', 'quit')->pluck('id');

        DB::table('share_links')->where('kind', 'habit-week')->delete();
        DB::table('share_links')->where('kind', 'habit')->whereIn('target_id', $quit)->delete();
        DB::table('tasks')->whereIn('habit_id', $quit)->update(['habit_id' => null]);
        DB::table('habit_checkins')->whereIn('habit_id', $quit)->delete();
        DB::table('habit_checkins')->whereIn('version', ['clean', 'slip'])->delete();
        // Apaga de vez, inclusive os que já estavam na lixeira (soft delete)
        DB::table('habits')->whereIn('id', $quit)->delete();

        $this->versions(self::VERSIONS);

        Schema::dropIfExists('habit_inventory_items');

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->dropColumn(self::CHECKIN_COLUMNS);
        });

        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn(self::HABIT_COLUMNS);
        });
    }

    /** Volta só a estrutura: os hábitos de largar apagados não voltam. */
    public function down(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            $table->string('direction', 8)->default('build');
            $table->string('cue_time', 255)->nullable();
            $table->string('cue_place', 255)->nullable();
            $table->string('cue_people', 255)->nullable();
            $table->string('cue_emotion', 255)->nullable();
            $table->string('reframe_cost', 1000)->nullable();
            $table->string('reframe_gain', 1000)->nullable();
            $table->string('commitment_device', 500)->nullable();
            $table->string('replacement', 500)->nullable();
            $table->string('partner_name', 120)->nullable();
            $table->string('partner_email', 255)->nullable();
            $table->string('habit_contract', 1000)->nullable();
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->string('cue_period', 12)->nullable();
            $table->string('cue_place', 120)->nullable();
            $table->string('cue_people', 120)->nullable();
            $table->string('cue_emotion', 120)->nullable();
            $table->string('note', 1000)->nullable();
        });

        Schema::create('habit_inventory_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('effect', 8)->default('neutral');
            $table->unsignedSmallInteger('order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'order']);
        });

        $this->versions([...self::VERSIONS, 'clean', 'slip']);
    }

    /** Mesma troca da restrição CHECK de version da migração add_quit_habits. */
    private function versions(array $values): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $list = implode(', ', array_map(fn ($v) => "'{$v}'", $values));
            DB::statement('ALTER TABLE habit_checkins DROP CONSTRAINT IF EXISTS habit_checkins_version_check');
            DB::statement("ALTER TABLE habit_checkins ADD CONSTRAINT habit_checkins_version_check CHECK (version IN ({$list}))");

            return;
        }

        Schema::table('habit_checkins', function (Blueprint $table) use ($values) {
            $table->enum('version', $values)->change();
        });
    }
};
