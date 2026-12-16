<?php

namespace App\Http\Resources;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Projeto com os números calculados das tarefas (ADR-025). Espera `category`,
 * `members` e `tasks.subtasks` carregados; as tarefas só saem por inteiro no
 * detalhe. `my_role` é o papel de quem pediu (ADR-026).
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /** @var bool Inclui as tarefas, com etapas e categoria (só no detalhe). */
    public bool $withTasks = false;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'category_id' => $this->category_id,
            'category' => $this->category ? [
                'id' => $this->category->id,
                'label' => $this->category->label,
                'color' => $this->category->color,
                'icon' => $this->category->icon,
                'quadrant' => $this->category->quadrant,
            ] : null,
            'target_date' => $this->target_date?->toDateString(),
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
            ...$this->summary(),
            'member_count' => $this->members->count(),
            'my_role' => $this->members->firstWhere('user_id', $request->user()?->id)?->role,
            // Mensagens novas para quem pediu (ADR-028), só na lista e no detalhe
            'unread_messages' => (int) ($this->resource->getAttribute('unread_messages') ?? 0),
            'tasks' => $this->when($this->withTasks, fn () => TaskResource::collection($this->tasks)),
        ];
    }
}
