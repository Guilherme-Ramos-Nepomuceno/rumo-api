<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Objective;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ObjectiveController extends Controller
{
    public function index(Request $request)
    {
        $objectives = $request->user()
            ->objectives()
            ->with(['category', 'tasks:id,title,status,category_id'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($objectives->map(fn ($o) => $this->format($o)));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string',
            'category_id' => ['nullable', 'uuid', $this->categoriaVisivel($request)],
            'target_date' => 'nullable|date',
            'status'      => 'in:active,achieved,abandoned',
        ]);

        $objective = $request->user()->objectives()->create($data);
        return response()->json($this->format($objective->load(['category', 'tasks'])), 201);
    }

    public function update(Request $request, Objective $objective)
    {
        abort_if($objective->user_id !== $request->user()->id, 403);

        $data = $request->validate([
            'title'       => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'category_id' => ['nullable', 'uuid', $this->categoriaVisivel($request)],
            'target_date' => 'nullable|date',
            'status'      => 'in:active,achieved,abandoned',
        ]);

        $objective->update($data);
        $objective->recalculateProgress();

        return response()->json($this->format($objective->load(['category', 'tasks'])));
    }

    public function destroy(Request $request, Objective $objective)
    {
        abort_if($objective->user_id !== $request->user()->id, 403);
        $objective->tasks()->detach();
        $objective->delete();
        return response()->json(null, 204);
    }

    public function attachTask(Request $request, Objective $objective, Task $task)
    {
        abort_if($objective->user_id !== $request->user()->id, 403);
        abort_if($task->user_id !== $request->user()->id, 403);

        $objective->tasks()->syncWithoutDetaching([$task->id]);
        $objective->recalculateProgress();

        return response()->json($this->format($objective->load(['category', 'tasks'])));
    }

    public function detachTask(Request $request, Objective $objective, Task $task)
    {
        abort_if($objective->user_id !== $request->user()->id, 403);

        $objective->tasks()->detach($task->id);
        $objective->recalculateProgress();

        return response()->json($this->format($objective->load(['category', 'tasks'])));
    }

    /**
     * A categoria precisa ser do próprio usuário ou do sistema — senão o
     * objetivo exporia label, cor e ícone de categorias de outras pessoas.
     */
    private function categoriaVisivel(Request $request)
    {
        return Rule::exists('categories', 'id')->where(function ($q) use ($request) {
            $q->where('user_id', $request->user()->id)->orWhere('is_system', true);
        });
    }

    private function format(Objective $o): array
    {
        return [
            'id'          => $o->id,
            'title'       => $o->title,
            'description' => $o->description,
            'category_id' => $o->category_id,
            'category'    => $o->category ? ['id' => $o->category->id, 'label' => $o->category->label, 'color' => $o->category->color, 'icon' => $o->category->icon] : null,
            'target_date' => $o->target_date?->toDateString(),
            'status'      => $o->status,
            'progress'    => $o->progress,
            'task_ids'    => $o->tasks?->pluck('id') ?? [],
            'task_count'  => $o->tasks?->count() ?? 0,
            'completed_task_count' => $o->tasks?->where('status', 'completed')->count() ?? 0,
            'created_at'  => $o->created_at->toIso8601String(),
        ];
    }
}
