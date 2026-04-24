<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'importance' => $this->importance,
            'expected_difficulty' => $this->expected_difficulty,
            'actual_difficulty' => $this->actual_difficulty,
            'expected_satisfaction' => $this->expected_satisfaction,
            'actual_satisfaction' => $this->actual_satisfaction,
            'progress' => $this->progress,
            'order' => $this->order,
            'start_date' => $this->start_date?->toIso8601String(),
            'end_date' => $this->end_date?->toIso8601String(),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'estimated_time' => $this->estimated_time,
            'elapsed_time' => $this->elapsed_time,
            'is_periodic' => $this->is_periodic,
            'periodic_value' => $this->periodic_value,
            'periodic_unit' => $this->periodic_unit,
            'current_subtask_index' => $this->current_subtask_index,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'category' => new CategoryResource($this->whenLoaded('category')),
            'subtasks' => SubtaskResource::collection($this->whenLoaded('subtasks')),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
