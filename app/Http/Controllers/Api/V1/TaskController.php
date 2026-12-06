<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Http\Resources\CategoryResource;
use App\Models\Subtask;
use App\Models\Task;
use App\Services\TaskProgressService;
use App\Services\KanbanSortService;
use App\Services\TaskRecurrenceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    protected $progressService;
    protected $sortService;
    protected $recurrenceService;

    public function __construct(
        TaskProgressService $progressService,
        KanbanSortService $sortService,
        TaskRecurrenceService $recurrenceService
    ) {
        $this->progressService = $progressService;
        $this->sortService = $sortService;
        $this->recurrenceService = $recurrenceService;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $tasks = $user->tasks()
            ->with(['category', 'subtasks'])
            ->where('status', '!=', 'completed')
            ->orderBy('order')
            ->get();

        // Inclui as do sistema: há tarefas nelas, e sem isso o app mostra o id cru.
        $categories = \App\Models\Category::visibleTo($user)->get();
        $activityCount = $user->tasks()->where('status', 'completed')->count();

        return response()->json([
            'data' => TaskResource::collection($tasks),
            'categories' => CategoryResource::collection($categories),
            'activity_count' => $activityCount
        ]);
    }

    public function history(Request $request)
    {
        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date'   => 'nullable|date_format:Y-m-d',
            'page'       => 'nullable|integer|min:1',
            // Busca e filtros da Agenda (PRD-002, seção 6): valem para a página e para os totais
            'q'           => 'nullable|string|max:100',
            'category_id' => 'nullable|string|max:255',
            'quadrant'    => ['nullable', Rule::in(\App\Models\Category::QUADRANTS)],
        ]);

        $query = $request->user()->tasks()
            ->where('status', 'completed');

        if (!empty($validated['q'])) {
            $term = '%'.mb_strtolower(trim($validated['q'])).'%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(title) LIKE ?', [$term])->orWhereRaw('LOWER(description) LIKE ?', [$term]));
        }

        if (!empty($validated['category_id'])) {
            $query->where('category_id', \App\Models\Category::resolveId($validated['category_id']));
        }

        if (!empty($validated['quadrant'])) {
            $query->whereIn('category_id', \App\Models\Category::select('id')->where('quadrant', $validated['quadrant']));
        }

        // Dias inteiros no fuso do usuário: o end_date inclui o próprio dia
        $tz = $this->userTimezone($request);
        if (!empty($validated['start_date'])) {
            $query->where('completed_at', '>=', Carbon::parse($validated['start_date'], $tz)->startOfDay()->utc());
        }

        if (!empty($validated['end_date'])) {
            $query->where('completed_at', '<=', Carbon::parse($validated['end_date'], $tz)->endOfDay()->utc());
        }

        // Totais de todo o histórico (não só da página), para o cabeçalho
        $stats = [
            'total' => (clone $query)->count(),
            'total_time_seconds' => (int) (clone $query)->sum('elapsed_time'),
        ];

        return TaskResource::collection($query->with(['category'])->latest('completed_at')->paginate(20))
            ->additional(['stats' => $stats]);
    }


    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:pending,in-progress,paused,completed',
            'category_id' => 'nullable|string',
            'habit_id' => ['nullable', 'uuid', $this->habitoProprio($request)],
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'start_time' => 'nullable|string',
            'end_time' => 'nullable|string',
            'estimated_time' => 'nullable|integer',
            // Sem notas esperadas (PRD-004, fase 1): só a avaliação do que aconteceu
            'is_periodic' => 'boolean',
            'periodic_value' => 'nullable|integer',
            'periodic_unit' => 'nullable|in:days,weeks,months',
            // Dias de uma tarefa semanal, de 0 (domingo) a 6 (sábado)
            'periodic_weekdays' => 'nullable|array|max:7',
            'periodic_weekdays.*' => 'integer|between:0,6|distinct',
            'tracks_time' => 'nullable|boolean',
            // Sem quantidade na tarefa (PRD-004, fase 5): contar é do contador ou do hábito
            // Comentário de quem concluiu (PRD-001, fase 4)
            'comments' => 'nullable|string|max:2000',
            // Sem campos por área (PRD-004, fase 6): entregável, destinatário, matéria
            // e exercício não são mais aceitos; o que já foi gravado fica no banco
            // até a fase 8 e a atualização parcial não mexe nele.
            'subtasks' => 'nullable|array',
            'subtasks.*.title' => 'required|string',
            'subtasks.*.estimated_time' => 'required|integer',
            'subtasks.*.done_criteria' => 'nullable|string|max:500',
            'subtasks.*.optimistic_time' => 'nullable|integer|min:1',
            'subtasks.*.pessimistic_time' => 'nullable|integer|min:1',
        ]);

        $data['category_id']   = \App\Models\Category::resolveId($data['category_id'] ?? null);
        $data['tracks_time']   = $data['tracks_time'] ?? true;
        $data['estimated_time'] = $data['estimated_time'] ?? 0;
        $data['elapsed_time']   = 0;

        return DB::transaction(function () use ($data, $request) {
            $task = $request->user()->tasks()->create(collect($data)->except('subtasks')->toArray());

            if (isset($data['subtasks'])) {
                foreach ($data['subtasks'] as $index => $subtaskData) {
                    $task->subtasks()->create(array_merge($subtaskData, ['order' => $index]));
                }
            }

            $this->progressService->updateTaskProgress($task);

            return new TaskResource($task->load(['category', 'subtasks']));
        });
    }

    public function show(Task $task)
    {
        Gate::authorize('view', $task);
        return new TaskResource($task->load(['category', 'subtasks']));
    }

    public function update(Request $request, Task $task)
    {
        Gate::authorize('update', $task);

        $data = $request->validate([
            'title' => 'string|max:255',
            'description' => 'nullable|string',
            'status' => 'in:pending,in-progress,paused,completed',
            'category_id' => 'nullable|string', // Flexível
            'habit_id' => ['nullable', 'uuid', $this->habitoProprio($request)],
            'progress' => 'integer|min:0|max:100',
            // Só a dificuldade (ADR-019): a satisfação não é mais aceita
            'actual_difficulty' => 'nullable|in:'.Task::DIFFICULTIES_RULE,
            'rating_source' => 'nullable|in:asked,default',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'start_time' => 'nullable|string',
            'end_time' => 'nullable|string',
            'estimated_time' => 'nullable|integer',
            'elapsed_time' => 'nullable|integer',
            'active_started_at' => 'nullable',
            'is_periodic' => 'nullable|boolean',
            'periodic_value' => 'nullable|integer',
            'periodic_unit' => 'nullable|in:days,weeks,months',
            // Dias de uma tarefa semanal, de 0 (domingo) a 6 (sábado)
            'periodic_weekdays' => 'nullable|array|max:7',
            'periodic_weekdays.*' => 'integer|between:0,6|distinct',
            'current_subtask_index' => 'nullable|integer',
            'tracks_time' => 'nullable|boolean',
            // Comentário de quem concluiu (PRD-001, fase 4)
            'comments' => 'nullable|string|max:2000',
            // Sem campos por área (PRD-004, fase 6): entregável, destinatário, matéria
            // e exercício não são mais aceitos; o que já foi gravado fica no banco
            // até a fase 8 e a atualização parcial não mexe nele.
            'subtasks' => 'nullable|array',
            'subtasks.*.id' => 'nullable|uuid',
            'subtasks.*.title' => 'required|string',
            'subtasks.*.estimated_time' => 'required|integer',
            'subtasks.*.done_criteria' => 'nullable|string|max:500',
            'subtasks.*.optimistic_time' => 'nullable|integer|min:1',
            'subtasks.*.pessimistic_time' => 'nullable|integer|min:1',
            'subtasks.*.completed' => 'boolean',
            // Etapa que a pessoa disse não ter feito ao concluir (PRD-001, fase 4)
            'subtasks.*.skipped' => 'boolean',
            // Dificuldade sentida na etapa, opcional (ADR-019)
            'subtasks.*.difficulty' => 'nullable|in:'.Task::DIFFICULTIES_RULE,
        ]);

        if (array_key_exists('category_id', $data)) {
            $resolvedCategoryId = \App\Models\Category::resolveId($data['category_id']);
            // Nunca apaga uma categoria existente se o front enviou vazio/legado inválido por perda de referência
            if ($resolvedCategoryId === null && $task->category_id !== null) {
                unset($data['category_id']);
            } else {
                $data['category_id'] = $resolvedCategoryId;
            }
        }

        // O dia da semana da próxima ocorrência é o do fuso da pessoa
        $tz = $this->userTimezone($request);

        return DB::transaction(function () use ($task, $data, $tz) {
            // Status antes da edição: a recorrência só dispara na transição para completed
            $wasCompleted = $task->status === 'completed';
            // Etapas abertas antes da edição: a que for fechada agora ganha o tempo dela
            $openSteps = $task->subtasks()->where('completed', false)->pluck('id')->all();

            $taskData = collect($data)->except('subtasks')->toArray();

            // active_started_at pode chegar como ms (número) — converter para datetime
            if (array_key_exists('active_started_at', $taskData) && is_numeric($taskData['active_started_at'])) {
                $ms = (int) $taskData['active_started_at'];
                $taskData['active_started_at'] = \Carbon\Carbon::createFromTimestampMs($ms);
            }

            // elapsed_time e estimated_time são NOT NULL no banco — nunca deixar null passar
            if (array_key_exists('elapsed_time', $taskData) && $taskData['elapsed_time'] === null) {
                $taskData['elapsed_time'] = $task->elapsed_time ?? 0;
            }
            if (array_key_exists('estimated_time', $taskData) && $taskData['estimated_time'] === null) {
                $taskData['estimated_time'] = $task->estimated_time ?? 0;
            }

            // Se o status mudar para completed e não tiver data de conclusão, define agora
            if (isset($taskData['status']) && $taskData['status'] === 'completed' && !$task->completed_at) {
                $taskData['completed_at'] = now();
            }

            // Em andamento com cronômetro precisa de início: sem ele, o front contaria
            // do zero a cada recarga. Quem não mandou o início começa agora.
            $status = $taskData['status'] ?? $task->status;
            $tracksTime = $taskData['tracks_time'] ?? $task->tracks_time;
            $startedAt = array_key_exists('active_started_at', $taskData) ? $taskData['active_started_at'] : $task->active_started_at;
            if ($status === 'in-progress' && $tracksTime !== false && empty($startedAt)) {
                $taskData['active_started_at'] = now();
            }

            $task->update($taskData);

            if (isset($data['subtasks'])) {
                $incomingIds = collect($data['subtasks'])->pluck('id')->filter()->toArray();
                
                // Remover subtasks que não estão no payload
                $task->subtasks()->whereNotIn('id', $incomingIds)->delete();

                $existingIds = $task->subtasks()->pluck('id')->all();

                foreach ($data['subtasks'] as $index => $subtaskData) {
                    // Limpar dados de subtask para evitar conflitos de massa
                    $subDataClean = collect($subtaskData)->except(['id', 'task_id', 'created_at', 'updated_at'])->toArray();
                    $attributes = array_merge($subDataClean, ['order' => $index]);
                    $id = $subtaskData['id'] ?? null;

                    if ($id && in_array($id, $existingIds, true)) {
                        $task->subtasks()->where('id', $id)->update($attributes);
                        continue;
                    }

                    // Etapa nova. O front manda um id gerado no navegador (ação otimista):
                    // ele não existe aqui, então é criação, e não um UPDATE que não acha
                    // nada (a etapa sumia no refresh). O id é mantido se estiver livre,
                    // para um reenvio não duplicar a etapa.
                    $subtask = $task->subtasks()->make($attributes);
                    if ($id && ! Subtask::whereKey($id)->exists()) {
                        $subtask->id = $id;
                    }
                    $subtask->save();
                }
                
                // Recalcular progresso
                $this->progressService->updateTaskProgress($task);
            }

            // Se o status mudou para completed, disparar lógica de conclusão e recorrência
            if ($task->status === 'completed') {
                $this->closeSubtasks($task);
            }
            $this->progressService->settleStepTimes($task, $openSteps);

            if ($task->status === 'completed') {
                if (! $wasCompleted) {
                    $this->recurrenceService->handleRecurrence($task, $tz);
                }
            }

            return new TaskResource($task->load(['category', 'subtasks']));
        });
    }

    public function complete(Request $request, Task $task)
    {
        Gate::authorize('update', $task);

        $data = $request->validate([
            // Avaliação opcional (PRD-001): concluir sem avaliar grava nulo. Só a dificuldade (ADR-019)
            'actual_difficulty' => 'nullable|in:'.Task::DIFFICULTIES_RULE,
            'rating_source' => 'nullable|in:asked,default',
            // Etapas não feitas (PRD-001, fase 4): ficam como não feitas
            'skipped_subtasks' => 'nullable|array',
            'skipped_subtasks.*' => 'uuid',
        ]);

        // Idempotente: concluir de novo uma tarefa já concluída não altera nada
        // (nem completed_at) e não gera outra ocorrência periódica.
        if ($task->status === 'completed') {
            return new TaskResource($task->load(['category', 'subtasks']));
        }

        $tz = $this->userTimezone($request);

        return DB::transaction(function () use ($task, $data, $tz) {
            $skipped = $data['skipped_subtasks'] ?? [];
            unset($data['skipped_subtasks']);
            $openSteps = $task->subtasks()->where('completed', false)->pluck('id')->all();

            if ($skipped !== []) {
                $task->subtasks()->whereIn('id', $skipped)->update(['completed' => false, 'completed_at' => null, 'skipped' => true]);
            }

            $task->update(array_merge($data, [
                'status' => 'completed',
                'progress' => 100,
                'completed_at' => now(),
            ]));

            $this->closeSubtasks($task);
            $this->progressService->settleStepTimes($task, $openSteps);

            // Trata recorrência
            $this->recurrenceService->handleRecurrence($task, $tz);

            return new TaskResource($task->load(['category', 'subtasks']));
        });
    }

    /**
     * Ao concluir, as etapas que faltavam contam como feitas, menos as que a
     * pessoa marcou como não feitas. Feita sem data (veio marcada do front)
     * ganha a data da conclusão.
     */
    private function closeSubtasks(Task $task): void
    {
        $task->subtasks()->where('completed', false)->where('skipped', false)->update([
            'completed' => true,
            'completed_at' => now(),
        ]);
        $task->subtasks()->where('completed', true)->whereNull('completed_at')->update(['completed_at' => now()]);
        $task->subtasks()->where('completed', true)->where('skipped', true)->update(['skipped' => false]);
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array',
            'items.*.id' => [
                'required',
                'uuid',
                Rule::exists('tasks', 'id')->where('user_id', $request->user()->id),
            ],
            'items.*.order' => 'required|integer',
            'items.*.status' => 'required|in:pending,in-progress,paused,completed',
        ]);

        $this->sortService->reorderTasks($data['items'], $request->user()->id);

        return response()->json(['message' => 'Tasks reordered successfully']);
    }

    public function destroy(Task $task)
    {
        Gate::authorize('delete', $task);
        $task->delete();
        return response()->json(null, 204);
    }

    public function clear(Request $request)
    {
        $request->user()->tasks()->delete();
        return response()->json(['message' => 'All tasks cleared successfully'], 200);
    }

    /**
     * Só dá para vincular a tarefa a um hábito do próprio usuário, e que não foi excluído.
     */
    private function habitoProprio(Request $request)
    {
        return Rule::exists('habits', 'id')
            ->where('user_id', $request->user()->id)
            ->whereNull('deleted_at');
    }
}
