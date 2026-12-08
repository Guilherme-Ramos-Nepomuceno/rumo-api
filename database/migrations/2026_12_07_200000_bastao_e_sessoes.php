<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Enviar e fazer junto (ADR-027):
 *
 * - `tasks.assignee_id`: quem está com a tarefa (no máximo uma pessoa).
 * - `task_deliveries`: a tarefa mandada para alguém, com nota, situação e o
 *   motivo da recusa.
 * - `batons`: o bastão de uma tarefa sem etapas ou de uma etapa. A chave
 *   única (`key`) é a trava no banco: duas pessoas não ficam com o mesmo.
 * - `work_sessions`: quem trabalhou, em qual tarefa ou etapa, de quando até
 *   quando. O tempo da tarefa e o da etapa passam a ser a soma delas, e
 *   `elapsed_time`/`active_started_at` ficam como resumo.
 *
 * O tempo que já existia vira sessões de quem criou a tarefa, para o total
 * não mudar: uma por etapa com tempo, uma para o resto da tarefa e uma aberta
 * para a tarefa em andamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignUuid('assignee_id')->nullable()->index()->constrained('users')->nullOnDelete();
        });

        Schema::create('task_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('from_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('to_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            // Para quem ainda não está no projeto: vale quando aceitar o convite
            $table->string('to_email')->nullable()->index();
            $table->string('note', 280)->nullable();
            $table->string('status')->default('pending');
            $table->string('decline_reason', 280)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->index(['to_user_id', 'status']);
        });

        Schema::create('batons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('subtask_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('key')->unique();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('taken_at')->nullable();
            $table->timestamp('parked_at')->nullable();
            // "Onde parei": a nota de quem liberou, para quem pegar depois
            $table->text('note')->nullable();
            $table->foreignUuid('noted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'parked_at']);
        });

        Schema::create('work_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained()->cascadeOnDelete();
            // Etapa apagada: o tempo fica na tarefa
            $table->foreignUuid('subtask_id')->nullable()->constrained()->nullOnDelete();
            // Conta excluída: o tempo fica no total, sem o nome
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->boolean('manual')->default(false);
            $table->boolean('released')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'ended_at']);
            $table->index(['user_id', 'ended_at']);
        });

        $this->convertExistingTime();
    }

    public function down(): void
    {
        Schema::dropIfExists('work_sessions');
        Schema::dropIfExists('batons');
        Schema::dropIfExists('task_deliveries');
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropForeign(['assignee_id']);
            $table->dropIndex(['assignee_id']);
        });
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('assignee_id');
        });
    }

    private function convertExistingTime(): void
    {
        DB::table('tasks')
            ->where(fn ($q) => $q->where('elapsed_time', '>', 0)->orWhereNotNull('active_started_at'))
            ->orderBy('id')
            ->chunk(200, function ($tasks) {
                foreach ($tasks as $task) {
                    $this->convertTask($task);
                }
            });
    }

    private function convertTask(object $task): void
    {
        $now = now();
        $rows = [];
        $session = fn (?string $subtaskId, Carbon $start, ?Carbon $end) => [
            'id' => (string) Str::uuid(),
            'task_id' => $task->id,
            'subtask_id' => $subtaskId,
            'user_id' => $task->user_id,
            'started_at' => $start,
            'ended_at' => $end,
            'manual' => false,
            'released' => false,
            'note' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $taskEnd = Carbon::parse($task->completed_at ?? $task->updated_at ?? $now);
        $steps = DB::table('subtasks')->where('task_id', $task->id)->orderBy('order')->get();
        $stepTime = 0;

        foreach ($steps as $step) {
            $seconds = (int) $step->elapsed_time;
            if ($seconds <= 0) {
                continue;
            }
            $end = Carbon::parse($step->completed_at ?? $task->completed_at ?? $task->updated_at ?? $now);
            $rows[] = $session($step->id, $end->copy()->subSeconds($seconds), $end);
            $stepTime += $seconds;
        }

        $rest = (int) $task->elapsed_time - $stepTime;
        if ($rest > 0) {
            $rows[] = $session(null, $taskEnd->copy()->subSeconds($rest), $taskEnd);
        }

        // Em andamento: a sessão aberta, na etapa atual (a primeira aberta) e com o bastão
        if ($task->status === 'in-progress' && $task->active_started_at) {
            $current = $steps->first(fn ($s) => ! $s->completed);
            $rows[] = $session($current?->id, Carbon::parse($task->active_started_at), null);
            DB::table('batons')->insert([
                'id' => (string) Str::uuid(),
                'task_id' => $task->id,
                'subtask_id' => $current?->id,
                'key' => $current ? 'step:'.$current->id : 'task:'.$task->id,
                'user_id' => $task->user_id,
                'taken_at' => $task->active_started_at,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($rows !== []) {
            DB::table('work_sessions')->insert($rows);
        }
    }
};
