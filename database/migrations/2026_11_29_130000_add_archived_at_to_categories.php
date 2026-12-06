<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Categoria arquivada (PRD-002, fase 3): some dos seletores, mas continua
 * existindo para o histórico e os relatórios mostrarem o nome dela.
 *
 * Água e Leitura deixam de ser categoria e ficam só como contadores (ADR-013):
 * as categorias da pessoa com esses nomes são arquivadas. Nada é apagado.
 */
return new class extends Migration
{
    // Fixo aqui para a migração não mudar se o catálogo mudar
    private const COUNTER_NAMES = ['agua', 'leitura'];

    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });

        $ids = DB::table('categories')
            ->whereNotNull('user_id')
            ->where('is_system', false)
            ->get(['id', 'label'])
            ->filter(fn ($c) => in_array(Str::lower(trim(Str::ascii((string) $c->label))), self::COUNTER_NAMES, true))
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('categories')->whereIn('id', $ids)->update(['archived_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
