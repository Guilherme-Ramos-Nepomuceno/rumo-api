<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Objetivo vira Projeto (ADR-025). Os objetivos passam para `projects` com o
 * mesmo id; "alcançado" vira "concluído" e "abandonado" vira "arquivado". A
 * tarefa passa a ter no máximo um projeto (`tasks.project_id`) no lugar da
 * ligação muitos para muitos (`objective_task`).
 *
 * Tarefa ligada a mais de um objetivo fica no mais recente, e a lista das que
 * saíram vai para o log, para conferir. O progresso guardado sai: a API o
 * calcula das tarefas e etapas.
 */
return new class extends Migration
{
    private const STATUS_UP = ['active' => 'active', 'achieved' => 'completed', 'abandoned' => 'archived'];

    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });

        foreach (DB::table('objectives')->orderBy('created_at')->get() as $o) {
            DB::table('projects')->insert([
                'id' => $o->id,
                'user_id' => $o->user_id,
                'category_id' => $o->category_id,
                'title' => $o->title,
                'description' => $o->description,
                'target_date' => $o->target_date ? Carbon::parse($o->target_date)->toDateString() : null,
                'status' => self::STATUS_UP[$o->status] ?? 'active',
                'created_at' => $o->created_at,
                'updated_at' => $o->updated_at,
            ]);
        }

        // Lidos antes de mexer em tasks: no SQLite, pôr a chave estrangeira
        // recria a tabela, e o DROP da antiga apaga em cascata o objective_task
        $links = DB::table('objective_task')
            ->join('objectives', 'objectives.id', '=', 'objective_task.objective_id')
            ->orderBy('objectives.created_at')
            ->orderBy('objectives.id')
            ->get(['objective_task.task_id', 'objective_task.objective_id']);

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignUuid('project_id')->nullable()->index()->constrained('projects')->nullOnDelete();
        });

        $this->moveLinks($links);

        Schema::dropIfExists('objective_task');
        Schema::dropIfExists('objectives');
    }

    /**
     * Cada tarefa fica no objetivo mais recente a que estava ligada.
     *
     * @param  Collection<int, \stdClass>  $links  task_id e objective_id
     */
    private function moveLinks(Collection $links): void
    {
        $conflicts = [];
        foreach ($links->groupBy('task_id') as $taskId => $rows) {
            $kept = $rows->last()->objective_id;
            DB::table('tasks')->where('id', $taskId)->update(['project_id' => $kept]);
            if ($rows->count() > 1) {
                $conflicts[] = [
                    'tarefa' => $taskId,
                    'ficou_em' => $kept,
                    'saiu_de' => $rows->slice(0, -1)->pluck('objective_id')->values()->all(),
                ];
            }
        }

        if ($conflicts !== []) {
            Log::warning('Tarefas em mais de um objetivo ficaram só no mais recente', ['tarefas' => $conflicts]);
        }
    }

    public function down(): void
    {
        Schema::create('objectives', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignUuid('category_id')->nullable()->constrained('categories')->onDelete('set null');
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->timestamp('target_date')->nullable();
            $table->enum('status', ['active', 'achieved', 'abandoned'])->default('active');
            $table->integer('progress')->default(0);
            $table->timestamps();
        });

        Schema::create('objective_task', function (Blueprint $table) {
            $table->foreignUuid('objective_id')->constrained('objectives')->onDelete('cascade');
            $table->foreignUuid('task_id')->constrained('tasks')->onDelete('cascade');
            $table->primary(['objective_id', 'task_id']);
        });

        $statusDown = array_flip(self::STATUS_UP);
        foreach (DB::table('projects')->orderBy('created_at')->get() as $p) {
            $total = DB::table('tasks')->where('project_id', $p->id)->count();
            $done = DB::table('tasks')->where('project_id', $p->id)->where('status', 'completed')->count();
            DB::table('objectives')->insert([
                'id' => $p->id,
                'user_id' => $p->user_id,
                'category_id' => $p->category_id,
                'title' => $p->title,
                'description' => $p->description,
                'target_date' => $p->target_date,
                'status' => $statusDown[$p->status] ?? 'active',
                'progress' => $total > 0 ? (int) round($done / $total * 100) : 0,
                'created_at' => $p->created_at,
                'updated_at' => $p->updated_at,
            ]);
        }

        DB::table('objective_task')->insertUsing(
            ['objective_id', 'task_id'],
            DB::table('tasks')->whereNotNull('project_id')->select(['project_id', 'id']),
        );

        Schema::table('tasks', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
            $table->dropIndex(['project_id']);
        });
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('project_id');
        });

        Schema::dropIfExists('projects');
    }
};
