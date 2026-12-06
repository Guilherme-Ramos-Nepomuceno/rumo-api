<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            // Importância < 7: o hábito fica em contemplating e volta a ser visto nesta data
            $table->date('revisit_on')->nullable();
            // Confiança < 7: a UI destaca a versão mínima nas etapas seguintes
            $table->boolean('needs_smaller')->default(false);
            // Consistência < 50% por 3 semanas: sugestão de voltar para acting (nunca automática)
            $table->boolean('suggest_downgrade')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn(['revisit_on', 'needs_smaller', 'suggest_downgrade']);
        });
    }
};
