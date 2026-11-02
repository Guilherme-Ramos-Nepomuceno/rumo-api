<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Vai no JWT ("ver"). Incrementar invalida todos os tokens do usuário de
        // uma vez: "sair de todos os dispositivos" e troca de senha.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('token_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('token_version');
        });
    }
};
