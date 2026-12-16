<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Conversation\Conversations;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\TaskResource;
use App\Models\Category;
use App\Models\Subtask;
use App\Models\Task;
use App\Services\KanbanSortService;
use App\Services\TaskProgressService;
use App\Services\TaskRecurrenceService;
use App\Work\Batons;
use App\Work\Deliveries;
use App\Work\WorkTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
        $tasks = WorkAccess::personalTasks($user)
            ->with(Task::RESOURCE_RELATIONS)
            ->where('status', '!=', 'completed')
            ->orderBy('order')
            ->get();

        // Inclui as do sistema: há tarefas nelas, e sem isso o app mostra o id cru.
        $categories = Category::visibleTo($user)->get();
        $activityCount = WorkAccess::personalTasks($user)->where('status', 'completed')->count();

        return response()->json([
            'data' => TaskResource::collection($tasks),
            'categories' => CategoryResource::collection($categories),
            'activity_count' => $activityCount,
        ]);
    }

    public function history(Request $request)
    {
        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1',
            // Busca e filtros da Agenda: valem para a página e para os totais
            'q' => 'nullable|string|max:100',
            'category_id' => 'nullable|string|max:255',
            'quadrant' => ['nullable', Rule::in(Category::QUADRANTS)],
        ]);

        $query = WorkAccess::personalTasks($request->user())
            ->where('status', 'completed');

        if (! empty($validated['q'])) {
            $term = '%'.mb_strtolower(trim($validated['q'])).'%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(title) LIKE ?', [$term])->orWhereRaw('LOWER(description) LIKE ?', [$term]));
        }

        if (! empty($validated['category_id'])) {
            $query->where('category_id', Category::resolveId($validated['category_id']));
        }

        if (! empty($validated['quadrant'])) {
            $query->whereIn('category_id', Category::select('id')->where('quadrant', $validated['quadrant']));
        }

        // Dias inteiros no fuso do usuário: o end_date inclui o próprio dia
        $tz = $this->userTimezone($request);
        if (! empty($validated['start_date'])) {
            $query->where('completed_at', '>=', Carbon::parse($validated['start_date'], $tz)->startOfDay()->utc());
        }

        if (! empty($validated['end_date'])) {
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
            'description' => 'nullable|string|max:'.Task::MAX_DESCRIPTION,
            'status' => 'nullable|in:pending,in-progress,paused,completed',
            'category_id' => 'nullable|string',
            'project_id' => $this->ownProject($request),
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'start_time' => 'nullable|string',
            'end_time' => 'nullable|string',
            'estimated_time' => 'nullable|integer',
            'is_periodic' => 'boolean',
            'periodic_value' => 'nullable|integer',
            'periodic_unit' => 'nullable|in:days,weeks,months',
            // Dias de uma tarefa semanal, de 0 (domingo) a 6 (sábado)
            'periodic_weekdays' => 'nullable|array|max:7',
            'periodic_weekdays.*' => 'integer|between:0,6|distinct',
            'tracks_time' => 'nullable|boolean',
            // Comentário de quem concluiu
            'comments' => 'nullable|string|max:2000',
            'subtasks' => 'nullable|array|max:'.Task::MAX_STEPS,
            'subtasks.*.title' => 'required|string|max:255',
            'subtasks.*.estimated_time' => 'required|integer',
            'subtasks.*.done_criteria' => 'nullable|string|max:500',
        ], Task::sizeMessages());

        $data['category_id'] = Category::resolveId($data['category_id'] ?? null);
        $data['tracks_time'] = $data['tracks_time'] ?? true;
        $data['estimated_time'] = $data['estimated_time'] ?? 0;
        $data['elapsed_time'] = 0;

        return DB::transaction(function () use ($data, $request) {
            $task = $request->user()->tasks()->create(collect($data)->except('subtasks')->toArray());

            if (isset($data['subtasks'])) {
                foreach ($data['subtasks'] as $index => $subtaskData) {
                    $task->subtasks()->create(array_merge($subtaskData, ['order' => $index]));
                }
            }

            $this->progressService->updateTaskProgress($task);

            // Criada em andamento: começa com a sessão de quem criou (ADR-027)
            if ($task->status === 'in-progress' && $task->tracks_time !== false) {
                Batons::play($task, $request->user());
            }

            return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
        });
    }

    public function show(Task $task)
    {
        Gate::authorize('view', $task);

        return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
    }

    public function update(Request $request, Task $task)
    {
        Gate::authorize('update', $task);

        $data = $request->validate([
            'title' => 'string|max:255',
            'description' => 'nullable|string|max:'.Task::MAX_DESCRIPTION,
            'status' => 'in:pending,in-progress,paused,completed',
            'category_id' => 'nullable|string', // Flexível
            // null tira a tarefa do projeto; sem a chave, o projeto fica
            'project_id' => $this->ownProject($request),
            'progress' => 'integer|min:0|max:100',
            // Só a dificuldade (ADR-019): a satisfação não é mais aceita
            'actual_difficulty' => 'nullable|in:'.Task::DIFFICULTIES_RULE,
            'rating_source' => 'nullable|in:asked,default',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'start_time' => 'nullable|string',
            'end_time' => 'nullable|string',
            'estimated_time' => 'nullable|integer',
            // O tempo vem das sessões (ADR-027): elapsed_time e active_started_at
            // não são aceitos. logged_time é "meu tempo nesta tarefa", anotado à mão
            'logged_time' => 'nullable|integer|min:0|max:31536000',
            'is_periodic' => 'nullable|boolean',
            'periodic_value' => 'nullable|integer',
            'periodic_unit' => 'nullable|in:days,weeks,months',
            // Dias de uma tarefa semanal, de 0 (domingo) a 6 (sábado)
            'periodic_weekdays' => 'nullable|array|max:7',
            'periodic_weekdays.*' => 'integer|between:0,6|distinct',
            'current_subtask_index' => 'nullable|integer',
            'tracks_time' => 'nullable|boolean',
            // Comentário de quem concluiu
            'comments' => 'nullable|string|max:2000',
            'subtasks' => 'nullable|array|max:'.Task::MAX_STEPS,
            'subtasks.*.id' => 'nullable|uuid',
            'subtasks.*.title' => 'required|string|max:255',
            'subtasks.*.estimated_time' => 'required|integer',
            'subtasks.*.done_criteria' => 'nullable|string|max:500',
            'subtasks.*.completed' => 'boolean',
            // Etapa que a pessoa disse não ter feito ao concluir
            'subtasks.*.skipped' => 'boolean',
            // Dificuldade sentida na etapa, opcional (ADR-019)
            'subtasks.*.difficulty' => 'nullable|in:'.Task::DIFFICULTIES_RULE,
        ], Task::sizeMessages());

        // Tirar do projeto (para outro ou para nenhum) é de quem pode excluir (ADR-026)
        if (array_key_exists('project_id', $data) && $data['project_id'] !== $task->project_id) {
            Gate::authorize('move', $task);
        }

        if (array_key_exists('category_id', $data)) {
            $resolvedCategoryId = Category::resolveId($data['category_id']);
            // Nunca apaga uma categoria existente se o front enviou vazio/legado inválido por perda de referência
            if ($resolvedCategoryId === null && $task->category_id !== null) {
                unset($data['category_id']);
            } else {
                $data['category_id'] = $resolvedCategoryId;
            }
        }

        // O dia da semana da próxima ocorrência é o do fuso da pessoa
        $tz = $this->userTimezone($request);

        $user = $request->user();

        return DB::transaction(function () use ($task, $data, $tz, $user) {
            WorkTime::adoptLegacy($task);
            // Status antes da edição: a recorrência só dispara na transição para completed
            $wasCompleted = $task->status === 'completed';
            $previousStatus = $task->status;
            $previousProject = $task->project_id;
            // Etapas abertas antes da edição: as sessões abertas nas que forem fechadas agora fecham
            $openSteps = $task->subtasks()->where('completed', false)->pluck('id')->all();

            $taskData = collect($data)->except(['subtasks', 'logged_time'])->toArray();

            // estimated_time é NOT NULL no banco — nunca deixar null passar
            if (array_key_exists('estimated_time', $taskData) && $taskData['estimated_time'] === null) {
                $taskData['estimated_time'] = $task->estimated_time ?? 0;
            }

            // Se o status mudar para completed e não tiver data de conclusão, define agora
            if (isset($taskData['status']) && $taskData['status'] === 'completed' && ! $task->completed_at) {
                $taskData['completed_at'] = now();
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

            if ($task->project_id !== $previousProject) {
                Deliveries::projectChanged($task);
            }

            // Se o status mudou para completed, disparar lógica de conclusão e recorrência
            if ($task->status === 'completed') {
                $this->closeSubtasks($task);
            }
            Batons::stepsClosed($task, $this->justClosed($task, $openSteps), $user);

            if (array_key_exists('logged_time', $data) && $data['logged_time'] !== null) {
                WorkTime::logManual($task, $user, (int) $data['logged_time']);
            }

            // O cronômetro anda pelo bastão (ADR-027): mudar o status pela edição
            // é o mesmo que dar play, pausar ou parar
            $statusChanged = isset($data['status']) && $data['status'] !== $previousStatus;
            if ($task->status === 'completed') {
                Batons::finish($task);
                if ($statusChanged) {
                    Conversations::completed($task, $user);
                }
            } elseif ($statusChanged && $task->status === 'in-progress' && $task->tracks_time !== false) {
                Batons::play($task, $user);
            } elseif ($statusChanged && $task->status === 'paused') {
                Batons::pause($task, $user);
            } elseif ($statusChanged && $task->status === 'pending') {
                Batons::releaseAllOf($task, $user);
            }
            WorkTime::sync($task);

            if ($task->status === 'completed' && ! $wasCompleted) {
                $this->recurrenceService->handleRecurrence($task, $tz);
            }

            return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
        });
    }

    /**
     * Das etapas abertas antes da operação, as que estão feitas agora, na
     * ordem das etapas.
     *
     * @param  list<string>  $openBefore
     * @return list<string>
     */
    private function justClosed(Task $task, array $openBefore): array
    {
        return $task->subtasks()->where('completed', true)->whereIn('id', $openBefore)->pluck('id')->all();
    }

    public function complete(Request $request, Task $task)
    {
        Gate::authorize('update', $task);

        $data = $request->validate([
            // Avaliação opcional: concluir sem avaliar grava nulo. Só a dificuldade (ADR-019)
            'actual_difficulty' => 'nullable|in:'.Task::DIFFICULTIES_RULE,
            'rating_source' => 'nullable|in:asked,default',
            // Etapas não feitas: ficam como não feitas
            'skipped_subtasks' => 'nullable|array',
            'skipped_subtasks.*' => 'uuid',
        ]);

        // Idempotente: concluir de novo uma tarefa já concluída não altera nada
        // (nem completed_at) e não gera outra ocorrência periódica.
        if ($task->status === 'completed') {
            return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
        }

        $tz = $this->userTimezone($request);
        $user = $request->user();

        return DB::transaction(function () use ($task, $data, $tz, $user) {
            WorkTime::adoptLegacy($task);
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
            Batons::stepsClosed($task, $this->justClosed($task, $openSteps), $user);
            Batons::finish($task);
            WorkTime::sync($task);
            Conversations::completed($task, $user);

            // Trata recorrência
            $this->recurrenceService->handleRecurrence($task, $tz);

            return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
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

    /**
     * Um projeto em que a pessoa está (ADR-025, ADR-026): o id de um projeto
     * de fora é recusado como inexistente.
     *
     * @return array<int, mixed>
     */
    private function ownProject(Request $request): array
    {
        return ['nullable', 'uuid', Rule::exists('project_members', 'project_id')->where('user_id', $request->user()->id)];
    }

    public function reorder(Request $request)
    {
        $user = $request->user();
        // O tamanho antes do resto: cada item confere no banco se é da pessoa,
        // e o Laravel roda essa consulta para todos mesmo com a lista longa demais
        $request->validate(['items' => 'required|array|max:'.Task::MAX_REORDER], Task::sizeMessages());
        $data = $request->validate([
            'items' => 'required|array',
            // Só as tarefas do Kanban da pessoa: as que ela criou e as que estão com ela (ADR-027)
            'items.*.id' => [
                'required',
                'uuid',
                Rule::exists('tasks', 'id')->where(fn ($q) => $q->whereIn('id', WorkAccess::personalTasks($user)->select('id'))),
            ],
            'items.*.order' => 'required|integer',
            'items.*.status' => 'required|in:pending,in-progress,paused,completed',
        ], Task::sizeMessages());

        $this->sortService->reorderTasks($data['items'], $user);

        return response()->json(['message' => 'Tasks reordered successfully']);
    }

    public function destroy(Task $task)
    {
        Gate::authorize('delete', $task);
        $task->delete();

        return response()->json(null, 204);
    }

    /**
     * Limpa a rotina pessoal, mas só apaga o que a pessoa pode excluir: o que
     * ela criou. A tarefa que outra pessoa mandou para ela (ADR-027) volta
     * para quem a criou, com o bastão dela solto.
     */
    public function clear(Request $request)
    {
        $user = $request->user();

        DB::transaction(function () use ($user) {
            $received = WorkAccess::personalTasks($user)->where('user_id', '!=', $user->id)->get();
            foreach ($received as $task) {
                Batons::releaseAllOf($task, $user);
                $task->forceFill(['assignee_id' => null])->save();
                WorkTime::sync($task);
            }

            WorkAccess::personalTasks($user)->where('user_id', $user->id)->delete();
        });

        return response()->json(['message' => 'All tasks cleared successfully'], 200);
    }
}
