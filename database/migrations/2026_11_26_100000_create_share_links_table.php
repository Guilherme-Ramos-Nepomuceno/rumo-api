<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// PRD-001, fase 6 (ADR-012): link público, só de leitura, para uma tarefa, um
// treino ou um hábito. Um link ativo por item; desativar apaga a linha.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('share_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            // task, habit (hábito de construir) ou habit-week (semana de um hábito de largar)
            $table->string('kind', 12);
            $table->uuid('target_id');
            // Extras marcados na folha de compartilhar (R4.2): time, rating, comments
            $table->json('includes');
            // Fuso de quem criou: decide o "hoje" dos hábitos na página pública
            $table->string('timezone', 64);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'kind', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_links');
    }
};
