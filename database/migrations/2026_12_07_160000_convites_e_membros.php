<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Convites e membros (ADR-026):
 *
 * - `project_members.sees_messages_since`: de quando a pessoa vê a conversa
 *   do projeto. Vazio vê tudo; com data, só dali em diante.
 * - `project_invites`: o convite, preso a um e-mail, com o token só em hash.
 * - `notices.emailed_at`: o aviso já foi no resumo diário por e-mail.
 * - `users.notice_digest`: a pessoa quer o resumo diário (liga por padrão).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_members', function (Blueprint $table) {
            $table->timestamp('sees_messages_since')->nullable();
        });

        Schema::create('project_invites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->foreignUuid('invited_by')->constrained('users')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->boolean('full_history')->default(false);
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'email']);
            $table->index('email');
        });

        Schema::table('notices', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notice_digest')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notice_digest'));
        Schema::table('notices', fn (Blueprint $table) => $table->dropColumn('emailed_at'));
        Schema::dropIfExists('project_invites');
        Schema::table('project_members', fn (Blueprint $table) => $table->dropColumn('sees_messages_since'));
    }
};
