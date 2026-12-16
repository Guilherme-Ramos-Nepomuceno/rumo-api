<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token pessoal para o terminal (ADR-030). O `rumo login` abre um pedido com
 * um código curto, que a pessoa aprova no navegador; o terminal então recebe
 * um token, guardado aqui só em hash, com escopo (ler, ou ler e escrever) e
 * os projetos que ele alcança. `messages.via` marca o que veio do terminal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminal_logins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('device_name', 60);
            // O código que a pessoa confere no navegador ("BCDF-GHJK")
            $table->string('user_code', 9)->unique();
            // O segredo que só o terminal tem, em hash: é ele que troca o pedido pelo token
            $table->string('device_code_hash', 64)->unique();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('scope', 8)->nullable();
            $table->boolean('all_projects')->default(true);
            $table->json('project_ids')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('denied_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('terminal_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('token_hash', 64)->unique();
            $table->string('scope', 8);
            $table->boolean('all_projects')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('terminal_token_projects', function (Blueprint $table) {
            $table->foreignUuid('terminal_token_id')->constrained('terminal_tokens')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->primary(['terminal_token_id', 'project_id']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('via', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('via');
        });
        Schema::dropIfExists('terminal_token_projects');
        Schema::dropIfExists('terminal_tokens');
        Schema::dropIfExists('terminal_logins');
    }
};
