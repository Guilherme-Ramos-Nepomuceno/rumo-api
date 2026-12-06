<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// PRD-001, fase 5 (ADR-011): hábitos de construir e de largar, pelas quatro leis
// de Hábitos Atômicos, e o inventário de hábitos.
return new class extends Migration
{
    private const OLD_VERSIONS = ['min', 'std', 'full', 'skip'];

    private const NEW_VERSIONS = ['min', 'std', 'full', 'skip', 'clean', 'slip'];

    public function up(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            // Construir (build) ou largar (quit). Os que já existem são de construir
            $table->string('direction', 8)->default('build');

            // Construir e largar
            $table->string('environment_cue', 500)->nullable();  // o que deixar à vista / o que tirar de vista
            $table->string('friction_plan', 500)->nullable();    // o que preparar antes / como dar mais trabalho

            // Construir
            $table->string('immediate_reward', 500)->nullable();

            // Largar: quando costuma acontecer
            $table->string('cue_time', 255)->nullable();
            $table->string('cue_place', 255)->nullable();
            $table->string('cue_people', 255)->nullable();
            $table->string('cue_emotion', 255)->nullable();
            // Largar: pouco atraente, difícil, no lugar disso, insatisfatório
            $table->string('reframe_cost', 1000)->nullable();
            $table->string('reframe_gain', 1000)->nullable();
            $table->string('commitment_device', 500)->nullable();
            $table->string('replacement', 500)->nullable();
            $table->string('partner_name', 120)->nullable();
            $table->string('partner_email', 255)->nullable();
            $table->string('habit_contract', 1000)->nullable();
        });

        Schema::table('habit_checkins', function (Blueprint $table) {
            // Deslize: o que estava acontecendo (tudo opcional)
            $table->string('cue_period', 12)->nullable(); // morning, afternoon, evening, night
            $table->string('cue_place', 120)->nullable();
            $table->string('cue_people', 120)->nullable();
            $table->string('cue_emotion', 120)->nullable();
            $table->string('note', 1000)->nullable();
        });

        $this->versions(self::NEW_VERSIONS);

        Schema::create('habit_inventory_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('effect', 8)->default('neutral'); // helps, hurts, neutral
            $table->unsignedSmallInteger('order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('habit_inventory_items');

        DB::table('habit_checkins')->whereIn('version', ['clean', 'slip'])->delete();
        $this->versions(self::OLD_VERSIONS);

        Schema::table('habit_checkins', function (Blueprint $table) {
            $table->dropColumn(['cue_period', 'cue_place', 'cue_people', 'cue_emotion', 'note']);
        });

        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn([
                'direction', 'environment_cue', 'friction_plan', 'immediate_reward',
                'cue_time', 'cue_place', 'cue_people', 'cue_emotion',
                'reframe_cost', 'reframe_gain', 'commitment_device', 'replacement',
                'partner_name', 'partner_email', 'habit_contract',
            ]);
        });
    }

    /**
     * O enum de version vira uma restrição CHECK no PostgreSQL (nome padrão
     * habit_checkins_version_check): troca a restrição. No SQLite dos testes,
     * o change() reconstrói a tabela.
     */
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
