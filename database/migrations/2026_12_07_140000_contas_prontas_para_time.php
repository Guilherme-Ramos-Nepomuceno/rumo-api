<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Contas prontas para time (ADR-026):
 *
 * - `project_members`: quem está em cada projeto, com o papel. Quem criou o
 *   projeto vira dono dele.
 * - `email_codes`: o código de 6 dígitos que confirma um e-mail, guardado só
 *   como hash. Um pendente por pessoa.
 * - `notices`: os avisos do sino.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->timestamps();

            $table->unique(['project_id', 'user_id']);
            $table->index('user_id');
        });

        $now = now();
        DB::table('projects')->select(['id', 'user_id'])->orderBy('id')->each(function ($project) use ($now) {
            DB::table('project_members')->insert([
                'id' => (string) Str::uuid(),
                'project_id' => $project->id,
                'user_id' => $project->user_id,
                'role' => 'owner',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        Schema::create('email_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('purpose');
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('notices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('text');
            $table->string('link')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
        Schema::dropIfExists('email_codes');
        Schema::dropIfExists('project_members');
    }
};
