<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Achar a tarefa sem a tela (ADR-030): pelo título (`rumo pegar "Revisar
 * contrato"`) e a que está com a pessoa agora (`rumo etapa`, `rumo pausar`).
 * Só o que WorkAccess deixa ver, então o limite de projetos do token vale.
 */
class TaskFinderController extends Controller
{
    /** Até 10 tarefas abertas cujo título tem o texto, sem diferença de maiúscula. */
    public function search(Request $request)
    {
        $data = $request->validate(['q' => 'required|string|min:1|max:120']);
        $needle = '%'.addcslashes(mb_strtolower(trim($data['q'])), '%_\\').'%';

        $tasks = WorkAccess::tasks($request->user())
            ->where('status', '!=', 'completed')
            ->whereRaw('lower(title) like ?', [$needle])
            ->with(Task::RESOURCE_RELATIONS)
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        return TaskResource::collection($tasks);
    }

    /** As tarefas em que a pessoa está com um bastão: a que está rodando primeiro. */
    public function holding(Request $request)
    {
        $me = $request->user();
        $tasks = WorkAccess::tasks($me)
            ->where('status', '!=', 'completed')
            ->whereHas('batons', fn (Builder $q) => $q->where('user_id', $me->id))
            ->with(Task::RESOURCE_RELATIONS)
            ->get()
            ->sortByDesc(fn (Task $t) => $t->batons->contains(fn ($b) => $b->user_id === $me->id && $b->parked_at === null))
            ->values();

        return TaskResource::collection($tasks);
    }
}
