<?php

namespace App\Http\Resources;

use App\Models\Subtask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Subtask */
class SubtaskResource extends JsonResource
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
            'estimated_time' => $this->estimated_time,
            'elapsed_time' => $this->elapsed_time,
            'completed' => $this->completed,
            'skipped' => (bool) $this->skipped,
            'difficulty' => $this->difficulty,
            'order' => $this->order,
            'sets' => $this->sets,
            'reps' => $this->reps,
            'load' => $this->load,
        ];
    }
}
