<?php

namespace App\Http\Resources;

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
            'status' => $this->status,
            // Só a avaliação do que aconteceu (PRD-004, fase 1), e só a dificuldade
            // (ADR-019): as notas esperadas e a satisfação ficam no banco, sem leitura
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
            'habit_id' => $this->habit_id,
            'tracks_time' => (bool) ($this->tracks_time ?? true),
            'quantity_target' => $this->quantity_target,
            'quantity_unit' => $this->quantity_unit,
            'quantity_done' => (float) ($this->quantity_done ?? 0),
            'deliverable' => $this->deliverable,
            'recipient_name' => $this->recipient_name,
            'recipient_email' => $this->recipient_email,
            'comments' => $this->comments,
            'tags' => $this->tags ?? [],
            'category_id' => $this->category_id,
            'category' => new CategoryResource($this->whenLoaded('category')),
            'subtasks' => SubtaskResource::collection($this->whenLoaded('subtasks')),
        ];
    }
}
