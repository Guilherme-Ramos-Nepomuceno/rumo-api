<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PRD-004, fases 3 e 4 (rotina leve).
 *
 * - Energia: um nível por dia (pouca, normal, boa) no lugar dos dois check-ins
 *   com físico e mental. Os antigos viram o nível do dia; a tabela antiga fica
 *   até a limpeza depois do piloto.
 * - Hábitos sem funil: o hábito está ativo ou pausado. Quem estava em
 *   Contemplação ou Preparação fica pausado, para a pessoa decidir se começa.
 * - O hábito deixa de virar tarefa: a ocorrência pendente que ninguém tocou sai;
 *   a tocada fica como tarefa comum, sem gerar a próxima. As concluídas ficam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('energy_levels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date'); // dia do usuário, não UTC
            $table->string('level', 8); // low, normal, good
            $table->timestamps();

            $table->unique(['user_id', 'date']);
        });

        // O dia vira o check-in mais tarde (o da tarde vale sobre o da manhã)
        $byDay = [];
        foreach (DB::table('energy_checkins')->orderBy('date')->orderBy('period')->get() as $c) {
            $average = ($c->physical + $c->mental) / 2;
            $byDay["{$c->user_id}|{$c->date}"] = [
                'user_id' => $c->user_id,
                'date'    => $c->date,
                'level'   => $average <= 2 ? 'low' : ($average >= 4 ? 'good' : 'normal'),
            ];
        }
        $now = now();
        foreach (array_chunk(array_values($byDay), 500) as $chunk) {
            DB::table('energy_levels')->insert(array_map(fn ($row) => $row + [
                'id'         => (string) \Illuminate\Support\Str::uuid(),
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }

        Schema::table('habits', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable()->after('stage');
        });
        DB::table('habits')
            ->where('direction', 'build')
            ->whereIn('stage', ['contemplating', 'preparing'])
            ->update(['paused_at' => $now]);

        $habitTasks = DB::table('tasks')->whereNotNull('habit_id')->where('status', '!=', 'completed');
        $untouched = (clone $habitTasks)
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('elapsed_time')->orWhere('elapsed_time', 0))
            ->where(fn ($q) => $q->whereNull('quantity_done')->orWhere('quantity_done', 0))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('subtasks')
                ->whereColumn('subtasks.task_id', 'tasks.id')->where('subtasks.completed', true))
            ->pluck('id');
        DB::table('subtasks')->whereIn('task_id', $untouched)->delete();
        DB::table('tasks')->whereIn('id', $untouched)->delete();
        (clone $habitTasks)->update(['is_periodic' => false]);
    }

    public function down(): void
    {
        Schema::table('habits', function (Blueprint $table) {
            $table->dropColumn('paused_at');
        });
        Schema::dropIfExists('energy_levels');
    }
};
