<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'order' => $this->order,
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
