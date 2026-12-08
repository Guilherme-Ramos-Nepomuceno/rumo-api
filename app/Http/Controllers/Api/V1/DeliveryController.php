<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use App\Models\TaskDelivery;
use App\Work\Deliveries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Mandar uma tarefa para alguém do projeto e o lado de quem recebe, as
 * Recebidas do Início (ADR-027). Entrega de outra pessoa volta 404.
 */
class DeliveryController extends Controller
{
    public function store(Request $request, Task $task, Deliveries $deliveries)
    {
        Gate::authorize('view', $task);
        $data = $request->validate([
            'to_user_id' => 'nullable|uuid|required_without:email',
            'email' => 'nullable|email|max:255|required_without:to_user_id',
            'note' => 'nullable|string|max:280',
        ]);

        if ($task->project_id !== null && ! Deliveries::canSend($request->user(), $task)) {
            abort(403, 'Só quem criou a tarefa, quem está com ela ou um dono do projeto pode mandá-la.');
        }

        $result = $deliveries->send($task, $request->user(), $data['to_user_id'] ?? null, $data['email'] ?? null, $data['note'] ?? null);

        return response()->json([
            'id' => $result['delivery']->id,
            'status' => $result['delivery']->status,
            // Só quando foi um convite: o link aparece uma vez, como no convite
            'invite_link' => $result['invite_link'],
        ], 201);
    }

    /** As tarefas mandadas para a pessoa que ela ainda não respondeu. */
    public function index(Request $request)
    {
        $user = $request->user();
        $received = TaskDelivery::pending()
            ->where('to_user_id', $user->id)
            ->whereIn('task_id', WorkAccess::tasks($user)->select('id'))
            ->with(['task:id,title,project_id,end_date', 'task.project:id,title', 'sender:id,name'])
            ->latest()
            ->get();

        return response()->json([
            'data' => $received->map(fn (TaskDelivery $d) => [
                'id' => $d->id,
                'task' => ['id' => $d->task->id, 'title' => $d->task->title, 'end_date' => $d->task->end_date?->toIso8601String()],
                'project' => $d->task->project ? ['id' => $d->task->project->id, 'title' => $d->task->project->title] : null,
                'from' => $d->sender?->name,
                'note' => $d->note,
                'sent_at' => $d->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    public function accept(Request $request, TaskDelivery $delivery)
    {
        $task = Deliveries::accept($this->mineOr404($request, $delivery), $request->user());

        return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
    }

    public function decline(Request $request, TaskDelivery $delivery)
    {
        $data = $request->validate(['reason' => 'required|string|max:280']);
        Deliveries::decline($this->mineOr404($request, $delivery), $request->user(), $data['reason']);

        return response()->json(null, 204);
    }

    private function mineOr404(Request $request, TaskDelivery $delivery): TaskDelivery
    {
        $user = $request->user();
        $task = $delivery->task;
        if ($delivery->to_user_id !== $user->id || ! $task || ! WorkAccess::canSeeTask($user, $task)) {
            abort(404);
        }

        return $delivery;
    }
}
