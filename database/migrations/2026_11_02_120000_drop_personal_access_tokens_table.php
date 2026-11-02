<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Tabela do Laravel Sanctum, que foi removido: a autenticação é por JWT.
        // Bancos criados antes desta limpeza ainda podem ter a tabela.
        Schema::dropIfExists('personal_access_tokens');
    }

    public function down(): void
    {
        // Nada a recriar: o Sanctum não faz mais parte do projeto
    }
};
