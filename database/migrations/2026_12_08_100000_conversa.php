<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversa ancorada no trabalho (ADR-028): mensagens de um projeto ou de uma
 * tarefa dele, as linhas de trabalho (eventos), menções, decisões e até onde
 * cada pessoa leu. `created_at` e `updated_at` guardam microssegundos: a
 * conversa pagina e busca o que mudou por eles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            // A conversa da tarefa. Excluir a tarefa deixa a mensagem na do projeto
            $table->foreignUuid('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            // Conta excluída: a mensagem fica, sem autor
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16)->default('message');
            $table->string('event', 32)->nullable();
            $table->text('body')->nullable();
            $table->json('task_refs')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('created_at', 6)->nullable();
            $table->timestamp('updated_at', 6)->nullable();

            $table->index(['project_id', 'created_at']);
            $table->index(['project_id', 'updated_at']);
            $table->index(['task_id', 'created_at']);
        });

        Schema::create('message_mentions', function (Blueprint $table) {
            $table->foreignUuid('message_id')->constrained('messages')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['message_id', 'user_id']);
        });

        Schema::create('message_reads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('task_id')->nullable()->constrained('tasks')->cascadeOnDelete();
            // project:{id} ou task:{id}: uma linha por pessoa e conversa
            $table->string('key', 64);
            $table->timestamp('read_at', 6);
            $table->timestamps();

            $table->unique(['user_id', 'key']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            // Mensagem que virou esta tarefa
            $table->foreignUuid('source_message_id')->nullable()->constrained('messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropForeign(['source_message_id']);
            $table->dropColumn('source_message_id');
        });
        Schema::dropIfExists('message_reads');
        Schema::dropIfExists('message_mentions');
        Schema::dropIfExists('messages');
    }
};
