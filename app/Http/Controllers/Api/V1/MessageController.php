<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Conversation\Conversations;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Message;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A conversa do projeto e a de cada tarefa dele (ADR-028). Quem está fora do
 * projeto recebe 404; quem entrou "só a partir de agora" não recebe, em
 * nenhuma rota, mensagem de antes de entrar (WorkAccess::messages()).
 */
class MessageController extends Controller
{
    public function projectIndex(Request $request, Project $project)
    {
        Gate::authorize('view', $project);
        $query = WorkAccess::messages($request->user())->where('messages.project_id', $project->id);

        return response()->json(Conversations::page($query, $request->user(), ...$this->cursor($request)));
    }

    public function taskIndex(Request $request, Task $task)
    {
        Gate::authorize('view', $task);
        $query = WorkAccess::messages($request->user())->where('messages.task_id', $task->id);

        return response()->json(Conversations::page($query, $request->user(), ...$this->cursor($request)));
    }

    public function store(Request $request, Project $project)
    {
        Gate::authorize('view', $project);
        $data = $this->validated($request, [
            'task_id' => ['nullable', 'uuid', Rule::exists('tasks', 'id')->where('project_id', $project->id)],
        ]);

        $task = isset($data['task_id']) ? Task::find($data['task_id']) : null;
        $message = Conversations::post($project, $task, $request->user(), $data['body'], $data['mentions'] ?? [], $data['tasks'] ?? []);

        return response()->json(['data' => Conversations::present(collect([$message]), $request->user())[0]], 201);
    }

    public function update(Request $request, Message $message)
    {
        $this->visible($request, $message);
        $data = $this->validated($request);

        Conversations::edit($message, $request->user(), $data['body'], $data['mentions'] ?? [], $data['tasks'] ?? []);

        return response()->json(['data' => Conversations::present(collect([$message->fresh()]), $request->user())[0]]);
    }

    public function destroy(Request $request, Message $message)
    {
        $this->visible($request, $message);
        Conversations::remove($message, $request->user());

        return response()->json(['data' => Conversations::present(collect([$message->fresh()]), $request->user())[0]]);
    }

    public function decision(Request $request, Message $message)
    {
        $this->visible($request, $message);
        $data = $request->validate(['decision' => 'required|boolean']);

        Conversations::decide($message, $request->user(), (bool) $data['decision']);

        return response()->json(['data' => Conversations::present(collect([$message->fresh()]), $request->user())[0]]);
    }

    public function toTask(Request $request, Message $message)
    {
        $this->visible($request, $message);
        $task = Conversations::toTask($message, $request->user(), $this->userTimezone($request));

        return (new TaskResource($task->load(Task::RESOURCE_RELATIONS)))->response()->setStatusCode($task->wasRecentlyCreated ? 201 : 200);
    }

    /** As decisões do projeto, das mais antigas para as mais novas. */
    public function decisions(Request $request, Project $project)
    {
        Gate::authorize('view', $project);
        $decisions = WorkAccess::messages($request->user())
            ->where('messages.project_id', $project->id)
            ->whereNotNull('messages.decided_at')
            ->whereNull('messages.deleted_at')
            ->orderBy('messages.decided_at')
            ->get();

        return response()->json(['data' => Conversations::present($decisions, $request->user())]);
    }

    public function readProject(Request $request, Project $project)
    {
        Gate::authorize('view', $project);
        Conversations::markRead($request->user(), $project);

        return response()->json(null, 204);
    }

    public function readTask(Request $request, Task $task)
    {
        Gate::authorize('view', $task);
        if ($task->project === null) {
            abort(404);
        }
        Conversations::markRead($request->user(), $task->project, $task);

        return response()->json(null, 204);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $extra = []): array
    {
        return $request->validate([
            'body' => 'required|string|max:'.Message::MAX,
            'mentions' => 'nullable|array|max:20',
            'mentions.*' => 'uuid',
            'tasks' => 'nullable|array|max:10',
            'tasks.*' => 'uuid',
            ...$extra,
        ]);
    }

    /** @return array{0: string|null, 1: string|null} */
    private function cursor(Request $request): array
    {
        $data = $request->validate([
            'before' => 'nullable|uuid',
            'since' => 'nullable|date',
        ]);
        if (isset($data['before'], $data['since'])) {
            throw ValidationException::withMessages(['since' => 'Use before ou since, não os dois.']);
        }

        $since = isset($data['since']) ? Carbon::parse($data['since'])->utc()->format('Y-m-d H:i:s.u') : null;

        return [$data['before'] ?? null, $since];
    }

    private function visible(Request $request, Message $message): void
    {
        if (! WorkAccess::canSeeMessage($request->user(), $message)) {
            abort(404);
        }
    }
}
