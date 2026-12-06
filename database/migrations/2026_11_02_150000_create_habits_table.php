<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('habits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');
            $table->string('title', 255);
            $table->string('identity_statement', 255)->nullable();
            // Estágios do Modelo Transteórico; consolidated = hábito já automático
            $table->enum('stage', ['contemplating', 'preparing', 'acting', 'maintaining', 'consolidated'])->default('contemplating');

            // Ruptura
            $table->text('rupture_note')->nullable();
            $table->unsignedTinyInteger('importance')->nullable(); // 0-10
            $table->unsignedTinyInteger('confidence')->nullable(); // 0-10

            // Plano (COM-B, WOOP, se-então)
            $table->enum('com_b_gap', ['capability', 'opportunity', 'motivation'])->nullable();
            $table->text('wish')->nullable();
            $table->text('outcome')->nullable();
            $table->text('obstacle')->nullable();
            $table->text('if_then_plan')->nullable();

            // Versões do hábito
            $table->string('min_version', 255)->nullable();
            $table->string('std_version', 255)->nullable();
            $table->string('full_version', 255)->nullable();
            $table->string('temptation_bundle', 255)->nullable();

            $table->unsignedTinyInteger('mental_effort')->nullable(); // 1-5
            $table->unsignedTinyInteger('physical_effort')->nullable(); // 1-5
            $table->date('start_date')->nullable();
            $table->timestamp('graduated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Separado do create: no Postgres a FK para a própria tabela precisa
        // da chave primária já criada
        Schema::table('habits', function (Blueprint $table) {
            $table->foreignUuid('anchor_habit_id')->nullable()->constrained('habits')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('habits');
    }
};
