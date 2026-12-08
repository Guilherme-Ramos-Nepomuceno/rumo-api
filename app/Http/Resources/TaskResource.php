<?php

namespace App\Http\Resources;

use App\Models\Baton;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Task */
class TaskResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'source_message_id' => $this->source_message_id,
            'status' => $this->status,
            // Só a avaliação do que aconteceu (ADR-016), e só a dificuldade (ADR-019)
            'actual_difficulty' => $this->actual_difficulty,
            'rating_source' => $this->rating_source,
            'progress' => $this->progress,
            'order' => $this->order,
            'start_date' => $this->start_date?->toIso8601String(),
            'end_date' => $this->end_date?->toIso8601String(),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'estimated_time' => $this->estimated_time,
            'elapsed_time' => $this->elapsed_time,
            'active_started_at' => $this->active_started_at?->toIso8601String(),
            'is_periodic' => $this->is_periodic,
            'periodic_value' => $this->periodic_value,
            'periodic_unit' => $this->periodic_unit,
            'periodic_weekdays' => $this->periodic_weekdays,
            'series_id' => $this->series_id,
            'current_subtask_index' => $this->current_subtask_index,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'tracks_time' => (bool) ($this->tracks_time ?? true),
            'comments' => $this->comments,
            'category_id' => $this->category_id,
            'project_id' => $this->project_id,
            // O nome do projeto, para quem lista sem a tela do projeto (o terminal, ADR-030)
            'project_title' => $this->whenLoaded('project', fn () => $this->project?->title),
            'category' => new CategoryResource($this->whenLoaded('category')),
            'subtasks' => SubtaskResource::collection($this->whenLoaded('subtasks')),
            // Fazer junto (ADR-027): quem está com a tarefa, se o projeto tem mais
            // gente e com quem está cada bastão (com a nota "Onde parei")
            'assignee' => $this->whenLoaded('assignee', fn () => $this->assignee ? ['id' => $this->assignee->id, 'name' => $this->assignee->name] : null),
            'shared' => $this->whenLoaded('project', fn () => $this->project !== null && $this->project->relationLoaded('members') && $this->project->members->count() > 1),
            'batons' => $this->whenLoaded('batons', fn () => $this->batonsFor($request)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function batonsFor(Request $request): array
    {
        $me = $request->user()?->id;

        return $this->batons
            ->filter(fn (Baton $b) => $b->user_id !== null || $b->note !== null)
            ->map(fn (Baton $b) => [
                'subtask_id' => $b->subtask_id,
                'holder' => $b->user ? ['id' => $b->user->id, 'name' => $b->user->name] : null,
                'since' => $b->user_id ? $b->taken_at?->toIso8601String() : null,
                'running' => $b->user_id !== null && $b->parked_at === null,
                'is_me' => $b->user_id !== null && $b->user_id === $me,
                'note' => $b->note !== null ? ['text' => $b->note, 'by' => $b->noter?->name] : null,
            ])
            ->values()
            ->all();
    }
}
