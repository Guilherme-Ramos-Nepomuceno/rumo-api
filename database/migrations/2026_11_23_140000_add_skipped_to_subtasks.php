<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ao concluir, a pessoa diz quais etapas (exercícios) não fez.
// "Não feita" não vira feita na conclusão e aparece assim no que for compartilhado.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->boolean('skipped')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn('skipped');
        });
    }
};
