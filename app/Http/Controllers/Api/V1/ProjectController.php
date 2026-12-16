<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Conversation\Conversations;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\Task;
use App\Work\Deliveries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Projetos (ADR-025). A tarefa entra e sai de um projeto pelo `project_id`
 * dela (POST e PUT /tasks); aqui ficam o projeto e o resumo calculado.
 * Quem está fora do projeto recebe 404, nunca 403: não confirma que existe.
 * Quem vê e quem mexe é decidido pela ProjectPolicy (ADR-026).
 */
class ProjectController extends Controller
{
    public function index(Request $request)
    {
        $projects = WorkAccess::projects($request->user())
            ->with(['category', 'members:id,project_id,user_id,role', 'tasks:id,project_id,status,elapsed_time', 'tasks.subtasks:id,task_id,completed'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Mensagens novas na conversa de cada projeto (ADR-028)
        $unread = Conversations::unreadByProject($request->user(), $projects->pluck('id')->all());
        $projects->each(fn (Project $p) => $p->setAttribute('unread_messages', $unread[$p->id] ?? 0));

        return ProjectResource::collection($projects);
    }

    public function show(Request $request, Project $project)
    {
        Gate::authorize('view', $project);

        $project->load(['category', 'members', 'tasks' => fn ($q) => $q->orderBy('end_date')->with(Task::RESOURCE_RELATIONS)]);
        $project->setAttribute('unread_messages', Conversations::unreadByProject($request->user(), [$project->id])[$project->id] ?? 0);

        return $this->full($project);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:'.Task::MAX_DESCRIPTION,
            'category_id' => ['nullable', 'uuid', $this->visibleCategory($request)],
            'target_date' => 'nullable|date',
            'status' => 'in:'.Project::STATUSES_RULE,
        ], Task::sizeMessages());

        $project = $request->user()->projects()->create($data);

        return (new ProjectResource($project->load(['category', 'members', 'tasks.subtasks'])))->response()->setStatusCode(201);
    }

    public function update(Request $request, Project $project)
    {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string|max:'.Task::MAX_DESCRIPTION,
            'category_id' => ['nullable', 'uuid', $this->visibleCategory($request)],
            'target_date' => 'nullable|date',
            'status' => 'in:'.Project::STATUSES_RULE,
        ], Task::sizeMessages());

        // Concluir, arquivar e reativar é dos donos
        if (isset($data['status']) && $data['status'] !== $project->status) {
            Gate::authorize('manage', $project);
        }

        $project->update($data);

        return new ProjectResource($project->load(['category', 'members', 'tasks.subtasks']));
    }

    /**
     * As tarefas ficam, só sem projeto (a chave estrangeira anula o vínculo), e
     * cada uma passa a ser só de quem a criou: quem a recebeu, quem trabalhava
     * nela e as entregas pendentes saem dela. Sem isto, a tarefa recebida
     * continuava no Kanban de quem a recebeu, que a lia e mexia, e sumia do de
     * quem a criou (ADR-026, ADR-027).
     */
    public function destroy(Project $project)
    {
        Gate::authorize('delete', $project);

        DB::transaction(function () use ($project) {
            $taskIds = $project->tasks()->pluck('id');
            $project->delete();
            Task::whereIn('id', $taskIds)->get()->each(fn (Task $task) => Deliveries::projectChanged($task));
        });

        return response()->json(null, 204);
    }

    private function full(Project $project): ProjectResource
    {
        $resource = new ProjectResource($project);
        $resource->withTasks = true;

        return $resource;
    }

    /**
     * A categoria precisa ser do próprio usuário ou do sistema: senão o
     * projeto exporia label, cor e ícone de categorias de outras pessoas.
     */
    private function visibleCategory(Request $request): Exists
    {
        return Rule::exists('categories', 'id')->where(function ($q) use ($request) {
            $q->where('user_id', $request->user()->id)->orWhere('is_system', true);
        });
    }
}
