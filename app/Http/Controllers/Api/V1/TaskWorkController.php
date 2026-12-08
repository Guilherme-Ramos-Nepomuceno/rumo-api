<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use App\Models\TaskDelivery;
use App\Work\Batons;
use App\Work\WorkTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * O bastão e o tempo por pessoa (ADR-027). Dar play pega o bastão; quem já
 * está com ele faz o play voltar 409 com o nome e o horário. Só um dono do
 * projeto toma o bastão de outra pessoa.
 */
class TaskWorkController extends Controller
{
    public function play(Request $request, Task $task)
    {
        Gate::authorize('update', $task);
        $data = $request->validate([
            'subtask_id' => 'nullable|uuid',
            'take_over' => 'boolean',
        ]);

        $takeOver = (bool) ($data['take_over'] ?? false);
        $project = $task->project;
        if ($takeOver && ! ($project && WorkAccess::ownsProject($request->user(), $project))) {
            abort(403, 'Só um dono do projeto toma o bastão de outra pessoa.');
        }

        Batons::play($task, $request->user(), $data['subtask_id'] ?? null, $takeOver);

        return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
    }

    /** Pausar guarda o bastão; com `release`, solta, e a nota vai para quem pegar depois. */
    public function pause(Request $request, Task $task)
    {
        Gate::authorize('update', $task);
        $data = $request->validate([
            'release' => 'boolean',
            'note' => 'nullable|string|max:500',
        ]);

        Batons::pause($task, $request->user(), (bool) ($data['release'] ?? false), $data['note'] ?? null);

        return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
    }

    /** Quem trabalhou na tarefa e quanto, e a última entrega dela. */
    public function work(Request $request, Task $task)
    {
        Gate::authorize('view', $task);
        $me = $request->user();
        $people = collect(WorkTime::byPerson($task))->map(fn (array $p) => [
            'name' => $p['name'],
            'seconds' => $p['seconds'],
            'running' => $p['running'],
            'is_me' => $p['user_id'] === $me->id,
        ]);
        $project = $task->project;
        $delivery = $task->deliveries()->with(['sender:id,name', 'recipient:id,name'])->latest()->first();

        return response()->json([
            'people' => $people->values(),
            'total' => $people->sum('seconds'),
            'can_take_over' => $project !== null && WorkAccess::ownsProject($me, $project),
            'delivery' => $delivery && $delivery->status !== TaskDelivery::CANCELED ? [
                'status' => $delivery->status,
                'from' => $delivery->sender?->name,
                'to' => $delivery->recipient->name ?? $delivery->to_email,
                'note' => $delivery->note,
                'decline_reason' => $delivery->decline_reason,
                'sent_at' => $delivery->created_at->toIso8601String(),
            ] : null,
        ]);
    }
}
