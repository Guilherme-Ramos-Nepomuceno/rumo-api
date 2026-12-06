<?php

namespace App\Http\Resources;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Category */
class CategoryResource extends JsonResource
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
            'label' => $this->label,
            'icon' => $this->icon,
            'color' => $this->color,
            'is_system' => $this->is_system,
            'is_recovery' => $this->is_recovery,
            'quadrant' => $this->quadrant,
            // Arquivada some dos seletores, mas o nome continua no histórico (PRD-002, fase 3)
            'archived' => $this->archived_at !== null,
            'tasks_count' => (int) ($this->tasks_count ?? 0),
        ];
    }
}
