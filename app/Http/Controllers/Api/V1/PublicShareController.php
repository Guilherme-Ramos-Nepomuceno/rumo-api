<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Models\Habit;
use App\Models\ShareLink;
use App\Models\Task;

/**
 * Página pública de um link de compartilhamento (ADR-012). Sem login: o token
 * é a chave. Devolve só os campos que o texto da fase 4 usa, e os extras
 * (tempo, como foi) só quando a pessoa os marcou. Nada de ids, categoria,
 * nem e-mails. Link vencido, desativado, de item apagado ou de tarefa que
 * quem compartilhou não vê mais (saiu do projeto, ADR-026) responde 404, sem
 * dizer qual dos casos.
 */
class PublicShareController extends Controller
{
    public function show(string $token)
    {
        $link = ShareLink::active()->where('token', $token)->first();
        abort_if($link === null, 404, 'Link não encontrado.');

        $shared = $link->kind === 'task' ? $this->task($link) : $this->habit($link);
        abort_if($shared === null, 404, 'Link não encontrado.');

        return response()
            ->json([
                'kind' => $link->kind,
                // O "hoje" de quem compartilhou, não o de quem abre
                'today' => now($link->timezone)->toDateString(),
                'expires_at' => $link->expires_at?->toIso8601String(),
                ...$shared,
            ])
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function task(ShareLink $link): ?array
    {
        $owner = $link->user;
        if ($owner === null) {
            return null;
        }
        $task = WorkAccess::createdTasks($owner)->with('subtasks')->find($link->target_id);
        if (! $task instanceof Task) {
            return null;
        }

        $time = $link->includes('time');
        $rating = $link->includes('rating');

        return ['task' => [
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status,
            'start_date' => $task->start_date?->toIso8601String(),
            'end_date' => $task->end_date?->toIso8601String(),
            'completed_at' => $task->completed_at?->toIso8601String(),
            'tracks_time' => (bool) ($task->tracks_time ?? true),
            'elapsed_time' => $time ? $task->elapsed_time : null,
            'actual_difficulty' => $rating ? $task->actual_difficulty : null,
            'comments' => $link->includes('comments') ? $task->comments : null,
            'subtasks' => $task->subtasks->map(fn ($s) => [
                'title' => $s->title,
                'completed' => (bool) $s->completed,
                'skipped' => (bool) $s->skipped,
                // A dificuldade da etapa é avaliação: só vai com "Como foi" (ADR-019)
                'difficulty' => $rating ? $s->difficulty : null,
            ])->values()->all(),
        ]];
    }

    private function habit(ShareLink $link): ?array
    {
        $habit = Habit::where('user_id', $link->user_id)->find($link->target_id);
        if ($habit === null) {
            return null;
        }

        return [
            'habit' => [
                'title' => $habit->title,
                'min_version' => $habit->min_version,
                'std_version' => $habit->std_version,
                'full_version' => $habit->full_version,
                'quantity_unit' => $habit->quantity_unit,
                'start_date' => $habit->start_date,
            ],
            // Só dia, versão e quantidade: o check-in não tem nota (ADR-019)
            'checkins' => $habit->checkins()
                ->orderBy('date')
                ->get(['date', 'version', 'quantity'])
                ->map(fn ($c) => [
                    'date' => $c->date,
                    'version' => $c->version,
                    'quantity' => $c->quantity,
                ])->all(),
        ];
    }
}
