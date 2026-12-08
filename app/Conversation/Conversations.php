<?php

namespace App\Conversation;

use App\Access\WorkAccess;
use App\Models\Category;
use App\Models\Message;
use App\Models\MessageRead;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use App\Notices\Notifier;
use App\Terminal\Terminal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A conversa ancorada no trabalho (ADR-028). Toda conversa é de um projeto ou
 * de uma tarefa dele; quem vê o quê é WorkAccess::messages(), que respeita de
 * quando cada pessoa vê a conversa. O trabalho (concluir, pegar e liberar o
 * bastão, enviar tarefa) entra como linha curta só em projeto com mais gente.
 */
final class Conversations
{
    /** Mensagens por página, para trás. */
    public const PAGE = 50;

    /** Folga da busca do que mudou: o que gravou logo antes do cursor volta de novo, e o front junta pelo id. */
    private const OVERLAP_SECONDS = 10;

    private const DIFFICULTY_WORDS = [
        'very-easy' => 'muito fácil',
        'easy' => 'fácil',
        'medium' => 'médio',
        'hard' => 'difícil',
        'very-hard' => 'muito difícil',
    ];

    /**
     * @param  list<string>  $mentionIds  pessoas marcadas com @: só as do projeto contam
     * @param  list<string>  $taskIds  tarefas marcadas com #: só as do projeto contam
     */
    public static function post(Project $project, ?Task $task, User $author, string $body, array $mentionIds = [], array $taskIds = []): Message
    {
        if ($task && $task->project_id !== $project->id) {
            throw ValidationException::withMessages(['task_id' => 'Esta tarefa não é deste projeto.']);
        }

        return DB::transaction(function () use ($project, $task, $author, $body, $mentionIds, $taskIds) {
            $message = Message::create([
                'project_id' => $project->id,
                'task_id' => $task?->id,
                'user_id' => $author->id,
                'kind' => Message::MESSAGE,
                'body' => trim($body),
                'task_refs' => self::taskRefs($project->id, $taskIds),
                // "Ana, pelo terminal" (ADR-030)
                'via' => Terminal::via($author),
            ]);
            self::mention($message, $project, $task, $author, $mentionIds);

            return $message;
        });
    }

    /**
     * Só quem escreveu edita, e só mensagem que não foi apagada. Quem passa a
     * ser marcado com @ na edição recebe o aviso; quem já estava, não de novo.
     *
     * @param  list<string>  $mentionIds
     * @param  list<string>  $taskIds
     */
    public static function edit(Message $message, User $user, string $body, array $mentionIds = [], array $taskIds = []): Message
    {
        self::ensureOwnOpen($message, $user);

        return DB::transaction(function () use ($message, $user, $body, $mentionIds, $taskIds) {
            $message->update([
                'body' => trim($body),
                'task_refs' => self::taskRefs($message->project_id, $taskIds),
                'edited_at' => now(),
            ]);
            self::mention($message, $message->project, $message->task, $user, $mentionIds);

            return $message;
        });
    }

    /** Apagar tira o texto: fica só "apagada", sem as marcas e sem ser decisão. */
    public static function remove(Message $message, User $user): void
    {
        self::ensureOwnOpen($message, $user);

        DB::transaction(function () use ($message) {
            $message->mentioned()->detach();
            $message->update([
                'body' => null,
                'task_refs' => null,
                'decided_at' => null,
                'decided_by' => null,
                'deleted_at' => now(),
            ]);
        });
    }

    /** Qualquer membro que vê a mensagem marca ou desmarca como decisão. */
    public static function decide(Message $message, User $user, bool $decision): Message
    {
        if (! $message->isOpenMessage()) {
            throw ValidationException::withMessages(['message' => 'Só uma mensagem pode virar decisão.']);
        }

        if ($decision && $message->decided_at === null) {
            $message->update(['decided_at' => now(), 'decided_by' => $user->id]);
        } elseif (! $decision && $message->decided_at !== null) {
            $message->update(['decided_at' => null, 'decided_by' => null]);
        }

        return $message;
    }

    /**
     * Mensagem vira tarefa com um toque: a primeira linha é o título, o texto
     * é a descrição, e a tarefa guarda o link para a mensagem. Tocar de novo
     * devolve a mesma tarefa.
     */
    public static function toTask(Message $message, User $user, string $timezone): Task
    {
        if (! $message->isOpenMessage()) {
            throw ValidationException::withMessages(['message' => 'Só uma mensagem pode virar tarefa.']);
        }

        $existing = WorkAccess::tasks($user)->where('source_message_id', $message->id)->first();
        if ($existing) {
            return $existing;
        }

        $today = Carbon::now($timezone)->toDateString();

        return $user->tasks()->create([
            'project_id' => $message->project_id,
            'category_id' => Category::resolveId(null),
            'title' => self::titleFrom((string) $message->body),
            'description' => $message->body,
            'status' => 'pending',
            'start_date' => $today,
            'end_date' => $today,
            'tracks_time' => true,
            'estimated_time' => 0,
            'elapsed_time' => 0,
            'source_message_id' => $message->id,
        ]);
    }

    /** A linha de trabalho na conversa, só em tarefa de projeto com mais gente. */
    public static function event(Task $task, ?User $by, string $event, string $text): void
    {
        if ($task->project_id === null || ProjectMember::where('project_id', $task->project_id)->count() < 2) {
            return;
        }

        Message::create([
            'project_id' => $task->project_id,
            'task_id' => $task->id,
            'user_id' => $by?->id,
            'kind' => Message::EVENT,
            'event' => $event,
            'body' => mb_substr($text, 0, Message::MAX),
            'via' => Terminal::via($by),
        ]);
    }

    public static function completed(Task $task, User $by): void
    {
        $word = self::DIFFICULTY_WORDS[$task->actual_difficulty ?? ''] ?? null;
        self::event($task, $by, 'completed', "concluiu {$task->title}".($word ? ", achou {$word}" : ''));
    }

    /**
     * Uma página da conversa, das mais novas para trás (`before`), ou o que
     * mudou desde o cursor da última busca (`since`): mensagens novas,
     * editadas, apagadas e decisões.
     *
     * @param  Builder<Message>  $query  já filtrada por WorkAccess::messages()
     * @return array{data: list<array<string, mixed>>, has_more: bool, cursor: string}
     */
    public static function page(Builder $query, User $viewer, ?string $before, ?string $since): array
    {
        $cursor = now()->subSeconds(self::OVERLAP_SECONDS)->format('Y-m-d\TH:i:s.uP');

        if ($since !== null) {
            $items = (clone $query)->where('messages.updated_at', '>', $since)
                ->orderBy('messages.created_at')->orderBy('messages.id')
                ->limit(200)->get();

            return ['data' => self::present($items, $viewer), 'has_more' => false, 'cursor' => $cursor];
        }

        if ($before !== null) {
            $anchor = (clone $query)->whereKey($before)->first();
            if (! $anchor) {
                abort(404);
            }
            $at = $anchor->preciseCreatedAt();
            $query->where(fn (Builder $q) => $q->where('messages.created_at', '<', $at)
                ->orWhere(fn (Builder $same) => $same->where('messages.created_at', $at)->where('messages.id', '<', $anchor->id)));
        }

        $items = $query->orderByDesc('messages.created_at')->orderByDesc('messages.id')->limit(self::PAGE + 1)->get();
        $hasMore = $items->count() > self::PAGE;

        return [
            'data' => self::present($items->take(self::PAGE)->reverse()->values(), $viewer),
            'has_more' => $hasMore,
            'cursor' => $cursor,
        ];
    }

    /** Abrir a conversa marca como lida até agora. */
    public static function markRead(User $user, Project $project, ?Task $task = null): void
    {
        $key = $task ? "task:{$task->id}" : "project:{$project->id}";
        $now = now();

        $updated = MessageRead::where('user_id', $user->id)->where('key', $key)->update(['read_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now]);
        if ($updated > 0) {
            return;
        }

        try {
            MessageRead::create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'task_id' => $task?->id,
                'key' => $key,
                'read_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Duas abas marcando ao mesmo tempo: a outra já gravou
        }
    }

    /**
     * Mensagens novas para a pessoa, por projeto: das outras pessoas, depois
     * da última leitura da conversa do projeto e, se forem de uma tarefa,
     * depois da leitura da conversa dela. Linha de trabalho não conta.
     *
     * @param  list<string>  $projectIds
     * @return array<string, int>
     */
    public static function unreadByProject(User $user, array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return WorkAccess::messages($user)
            ->whereIn('messages.project_id', $projectIds)
            ->where('messages.kind', Message::MESSAGE)
            ->whereNull('messages.deleted_at')
            ->where(fn (Builder $q) => $q->whereNull('messages.user_id')->orWhere('messages.user_id', '!=', $user->id))
            ->leftJoin('message_reads as pr', fn ($j) => $j->on('pr.project_id', '=', 'messages.project_id')
                ->whereNull('pr.task_id')->where('pr.user_id', '=', $user->id))
            ->leftJoin('message_reads as tr', fn ($j) => $j->on('tr.task_id', '=', 'messages.task_id')
                ->where('tr.user_id', '=', $user->id))
            ->where(fn (Builder $q) => $q->whereNull('pr.read_at')->orWhereColumn('messages.created_at', '>', 'pr.read_at'))
            ->where(fn (Builder $q) => $q->whereNull('tr.read_at')->orWhereColumn('messages.created_at', '>', 'tr.read_at'))
            ->groupBy('messages.project_id')
            ->selectRaw('messages.project_id as pid, count(*) as total')
            ->toBase()
            ->pluck('total', 'pid')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * As mensagens como o front espera, com o cartão atual das tarefas
     * marcadas com # (só as que quem vê ainda enxerga).
     *
     * @param  Collection<int, Message>  $messages
     * @return list<array<string, mixed>>
     */
    public static function present(Collection $messages, User $viewer): array
    {
        $messages = new EloquentCollection($messages->all());
        $messages->load(['author:id,name', 'decider:id,name', 'mentioned:id,name', 'task:id,title', 'spawnedTasks:id,title,source_message_id']);

        $refIds = $messages->flatMap(fn (Message $m) => $m->task_refs ?? [])->unique()->values()->all();
        $cards = $refIds === [] ? collect() : WorkAccess::tasks($viewer)
            ->whereIn('id', $refIds)
            ->with(['subtasks:id,task_id,completed', 'assignee:id,name'])
            ->get(['id', 'title', 'status', 'assignee_id', 'project_id'])
            ->keyBy('id');

        return $messages->map(function (Message $m) use ($viewer, $cards) {
            $deleted = $m->deleted_at !== null;
            $spawned = $m->spawnedTasks->first();

            return [
                'id' => $m->id,
                'project_id' => $m->project_id,
                'task_id' => $m->task_id,
                'task_title' => $m->task?->title,
                'kind' => $m->kind,
                'event' => $m->event,
                'author' => $m->author ? ['id' => $m->author->id, 'name' => $m->author->name] : null,
                'via' => $m->via,
                'is_me' => $m->getAttribute('user_id') === $viewer->id,
                'body' => $deleted ? null : $m->body,
                'mentions' => $deleted ? [] : $m->mentioned->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
                'task_cards' => $deleted ? [] : collect($m->task_refs ?? [])
                    ->map(fn (string $id) => $cards->get($id))
                    ->filter()
                    ->map(fn (Task $t) => [
                        'id' => $t->id,
                        'title' => $t->title,
                        'status' => $t->status,
                        'assignee' => $t->assignee?->name,
                        'steps_done' => $t->subtasks->where('completed', true)->count(),
                        'steps_total' => $t->subtasks->count(),
                    ])->values()->all(),
                'decision' => $m->decided_at !== null,
                'decided_by' => $m->decider?->name,
                'spawned_task' => $spawned ? ['id' => $spawned->id, 'title' => $spawned->title] : null,
                'edited' => $m->edited_at !== null && ! $deleted,
                'deleted' => $deleted,
                'created_at' => $m->created_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /** O título da tarefa que nasce de uma mensagem: a primeira linha, curta. */
    public static function titleFrom(string $body): string
    {
        $line = collect(preg_split('/\R/u', trim($body)) ?: [])->first(fn (string $l) => trim($l) !== '') ?? '';
        $line = trim((string) preg_replace('/\s+/u', ' ', $line));
        if (mb_strlen($line) <= 120) {
            return $line === '' ? 'Tarefa da conversa' : $line;
        }

        $cut = mb_substr($line, 0, 119);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > 60 ? mb_substr($cut, 0, $space) : $cut).'…';
    }

    /**
     * @param  list<string>  $taskIds
     * @return list<string>|null
     */
    private static function taskRefs(string $projectId, array $taskIds): ?array
    {
        if ($taskIds === []) {
            return null;
        }

        $valid = Task::where('project_id', $projectId)->whereIn('id', $taskIds)->pluck('id')->all();

        return $valid === [] ? null : array_values(array_intersect(array_unique($taskIds), $valid));
    }

    /** @param  list<string>  $mentionIds */
    private static function mention(Message $message, Project $project, ?Task $task, User $author, array $mentionIds): void
    {
        $members = ProjectMember::where('project_id', $project->id)->whereIn('user_id', $mentionIds)
            ->where('user_id', '!=', $author->id)->pluck('user_id')->all();
        $already = $message->mentioned()->pluck('users.id')->all();
        $message->mentioned()->sync($members);

        $where = $task ? $task->title : $project->title;
        $excerpt = mb_strimwidth((string) $message->body, 0, 80, '…');
        foreach (User::whereIn('id', array_diff($members, $already))->get() as $person) {
            Notifier::notify($person, 'mencao', "{$author->name} mencionou você em {$where}: {$excerpt}", '/projetos/'.$project->id);
        }
    }

    private static function ensureOwnOpen(Message $message, User $user): void
    {
        if ($message->getAttribute('user_id') !== $user->id || ! $message->isOpenMessage()) {
            abort(403, 'Só quem escreveu mexe na mensagem.');
        }
    }
}
