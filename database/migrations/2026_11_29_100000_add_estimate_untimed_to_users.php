<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opção de estimar o tempo das atividades registradas sem tempo (ADR-010).
 *
 * Ligada (padrão, o comportamento de antes): a Estamina usa o tempo informado na
 * conclusão ou a mediana do histórico. Desligada: atividade sem tempo fica fora
 * da carga e o app não pergunta quanto durou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('estimate_untimed')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('estimate_untimed');
        });
    }
};
