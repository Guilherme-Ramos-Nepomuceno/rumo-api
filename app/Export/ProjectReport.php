<?php

namespace App\Export;

use App\Access\WorkAccess;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use App\Work\WorkTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * O projeto como documento (ADR-029): capa, resumo, tarefas por situação,
 * decisões, marcos e, se pedido, a conversa como anexo. Sai como uma lista
 * de blocos neutros, que DocxWriter e MarkdownWriter desenham, para o mesmo
 * conteúdo sair no Word, no Markdown, no navegador e no terminal.
 *
 * Só vai o que quem exporta pode ver: a conversa respeita o histórico dela
 * (WorkAccess::messages()), a soma de tempo por pessoa no projeto é só a
 * dela, e a dificuldade só vai se ela anota a dificuldade.
 */
final class ProjectReport
{
    private const STATUS_TITLES = [
        'in-progress' => 'Em andamento',
        'paused' => 'Pausadas',
        'pending' => 'A fazer',
        'completed' => 'Concluídas',
    ];

    private const DIFFICULTY_WORDS = [
        'very-easy' => 'muito fácil',
        'easy' => 'fácil',
        'medium' => 'médio',
        'hard' => 'difícil',
        'very-hard' => 'muito difícil',
    ];

    private const PROJECT_STATUS = ['active' => 'Ativo', 'completed' => 'Concluído', 'archived' => 'Arquivado'];

    /** @var list<array{0: string, 1: string, 2?: int}> */
    private array $blocks = [];

    /** @var array<string, list<array{user_id: string|null, name: string|null, seconds: int, running: bool}>> */
    private array $people = [];

    private function __construct(
        private readonly Project $project,
        private readonly User $viewer,
        private readonly string $timezone,
    ) {}

    /**
     * @return list<array{0: string, 1: string, 2?: int}> Blocos: title, h1, h2, p, muted, li (com o nível)
     */
    public static function build(Project $project, User $viewer, string $timezone, bool $withConversation): array
    {
        $report = new self($project, $viewer, $timezone);
        $project->load([
            'members.user:id,name',
            'tasks' => fn ($q) => $q->orderBy('end_date')->orderBy('created_at'),
            'tasks.subtasks' => fn ($q) => $q->orderBy('order'),
            'tasks.assignee:id,name',
        ]);

        $report->cover();
        $report->summary();
        $report->tasks();
        $report->decisions();
        $report->milestones();
        if ($withConversation) {
            $report->conversation();
        }

        return $report->blocks;
    }

    /** Nome do arquivo: rumo-<projeto>-<data>.<extensão>, só com letras simples. */
    public static function filename(Project $project, string $extension, string $timezone): string
    {
        $slug = Str::slug($project->title) ?: 'projeto';

        return 'rumo-'.mb_substr($slug, 0, 60).'-'.Carbon::now($timezone)->format('Y-m-d').'.'.$extension;
    }

    private function add(string $kind, string $text, int $level = 0): void
    {
        $this->blocks[] = $kind === 'li' ? [$kind, $text, $level] : [$kind, $text];
    }

    private function cover(): void
    {
        $p = $this->project;
        $this->add('title', $p->title);
        if ($p->description) {
            $this->add('p', $p->description);
        }

        $period = 'Desde '.$this->date($p->created_at);
        if ($p->target_date) {
            $period .= ' · prazo '.$this->day($p->target_date);
        }
        $this->add('muted', $period.' · '.(self::PROJECT_STATUS[$p->status] ?? $p->status));

        $people = $p->members->sortBy('created_at')->map(fn (ProjectMember $m) => ($m->user->name ?? 'Conta excluída')
            .($m->role === ProjectMember::OWNER ? ' (dono)' : ''))->implode(', ');
        $this->add('muted', 'Pessoas: '.$people);
        $this->add('muted', 'Exportado em '.Carbon::now($this->timezone)->format('d/m/Y H:i').' por '.$this->viewer->name);
    }

    private function summary(): void
    {
        $s = $this->project->summary();
        $this->add('h1', 'Resumo');

        // Arredonda como a página do projeto (projectProgress, no front)
        $progress = $s['work_total'] > 0 ? (int) round($s['work_done'] * 100 / $s['work_total']) : 0;
        $this->add('li', "Progresso: {$progress}%");
        $this->add('li', "{$s['completed_task_count']} de {$s['task_count']} tarefas concluídas, ".($s['task_count'] - $s['completed_task_count']).' abertas');
        if ($this->project->target_date) {
            $this->add('li', 'Prazo: '.$this->day($this->project->target_date));
        }
        $total = 0;
        $mine = 0;
        foreach ($this->project->tasks as $task) {
            foreach ($this->peopleOf($task) as $person) {
                $total += $person['seconds'];
                $mine += $person['user_id'] === $this->viewer->id ? $person['seconds'] : 0;
            }
        }
        if ($total > 0) {
            $this->add('li', 'Tempo gasto: '.self::duration($total));
            // A soma por pessoa no projeto é só de quem exporta (ADR-027)
            $this->add('li', 'Seu tempo no projeto: '.self::duration($mine));
        }
    }

    private function tasks(): void
    {
        if ($this->project->tasks->isEmpty()) {
            return;
        }
        $this->add('h1', 'Tarefas');

        $byStatus = $this->project->tasks->groupBy('status');
        foreach (self::STATUS_TITLES as $status => $title) {
            /** @var Collection<int, Task>|null $tasks */
            $tasks = $byStatus->get($status);
            if (! $tasks || $tasks->isEmpty()) {
                continue;
            }
            $this->add('h2', "{$title} ({$tasks->count()})");
            foreach ($tasks as $task) {
                $this->task($task);
            }
        }
    }

    private function task(Task $task): void
    {
        $this->add('li', $task->title);

        $details = [];
        if ($task->assignee) {
            $details[] = 'com '.$task->assignee->name;
        }
        if ($task->status === 'completed' && $task->completed_at) {
            $details[] = 'concluída em '.$this->date($task->completed_at);
        } elseif ($task->end_date) {
            $details[] = 'prazo '.$this->day($task->end_date);
        }
        $people = $this->peopleOf($task);
        $total = array_sum(array_column($people, 'seconds'));
        if ($total > 0) {
            $details[] = self::duration($total);
        }
        if ($word = $this->difficulty($task->actual_difficulty)) {
            $details[] = $word;
        }
        if ($details !== []) {
            $this->add('li', ucfirst(implode(' · ', $details)), 1);
        }
        // Quem trabalhou e quanto, por tarefa (o que a página do projeto já mostra)
        if (count($people) > 1) {
            $this->add('li', 'Quem trabalhou: '.collect($people)
                ->map(fn (array $p) => ($p['name'] ?? 'Conta excluída').' '.self::duration($p['seconds']))->implode(', '), 1);
        }

        foreach ($task->subtasks as $step) {
            $parts = [];
            if ($step->completed && (int) $step->elapsed_time > 0) {
                $parts[] = self::duration((int) $step->elapsed_time);
            }
            if ($word = $this->difficulty($step->difficulty ?? null)) {
                $parts[] = $word;
            }
            $mark = $step->completed ? '[x]' : ($step->skipped ? '[–]' : '[ ]');
            $this->add('li', "{$mark} {$step->title}".($parts ? ' ('.implode(', ', $parts).')' : ''), 1);
        }
    }

    private function decisions(): void
    {
        $decisions = WorkAccess::messages($this->viewer)
            ->where('messages.project_id', $this->project->id)
            ->whereNotNull('messages.decided_at')
            ->whereNull('messages.deleted_at')
            ->with('author:id,name')
            ->orderBy('messages.decided_at')
            ->get();
        if ($decisions->isEmpty()) {
            return;
        }

        $this->add('h1', 'Decisões');
        foreach ($decisions as $d) {
            $this->add('li', trim((string) $d->body).' — '.($d->author->name ?? 'Conta excluída').', '.$this->date($d->created_at));
        }
    }

    /** O começo do projeto e cada tarefa concluída, na ordem. */
    private function milestones(): void
    {
        $items = collect([[$this->project->created_at, 'Projeto criado']]);
        foreach ($this->project->tasks as $task) {
            if ($task->status === 'completed' && $task->completed_at) {
                $items->push([$task->completed_at, "Concluída: {$task->title}"]);
            }
        }
        if ($items->count() < 2) {
            return;
        }

        $this->add('h1', 'Marcos');
        foreach ($items->sortBy(fn (array $i) => $i[0]?->getTimestamp() ?? 0)->take(200) as [$at, $text]) {
            $this->add('li', ($at ? $this->date($at).' — ' : '').$text);
        }
    }

    private function conversation(): void
    {
        $messages = WorkAccess::messages($this->viewer)
            ->where('messages.project_id', $this->project->id)
            ->with(['author:id,name', 'task:id,title'])
            ->orderBy('messages.created_at')
            ->orderBy('messages.id')
            ->get();

        $this->add('h1', 'Anexo: conversa');
        if ($messages->isEmpty()) {
            $this->add('p', 'Sem mensagens que você possa ver.');

            return;
        }

        foreach ($messages as $m) {
            $when = Carbon::parse($m->created_at)->setTimezone($this->timezone)->format('d/m/Y H:i');
            $who = $m->author->name ?? 'Conta excluída';
            $where = $m->task ? " [{$m->task->title}]" : '';
            $text = match (true) {
                $m->deleted_at !== null => '(mensagem apagada)',
                $m->kind === Message::EVENT => ($m->author ? "{$who} " : '').$m->body,
                default => "{$who}: ".$m->body.($m->decided_at ? ' (decisão)' : '').($m->edited_at ? ' (editada)' : ''),
            };
            $this->add('p', "{$when}{$where} · {$text}");
        }
    }

    private function difficulty(?string $value): ?string
    {
        if (! $this->viewer->getAttribute('rate_difficulty') || $value === null) {
            return null;
        }

        return self::DIFFICULTY_WORDS[$value] ?? null;
    }

    /** Um instante, no fuso de quem exporta. */
    private function date(mixed $value): string
    {
        return Carbon::parse($value)->setTimezone($this->timezone)->format('d/m/Y');
    }

    /** Um dia sem hora (prazo): nunca passa pelo fuso, que o jogaria para o dia anterior. */
    private function day(mixed $value): string
    {
        return Carbon::parse($value)->format('d/m/Y');
    }

    /** @return list<array{user_id: string|null, name: string|null, seconds: int, running: bool}> */
    private function peopleOf(Task $task): array
    {
        return $this->people[$task->id] ??= WorkTime::byPerson($task);
    }

    /** "2h 05min", "45min", "menos de 1 min". */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return 'menos de 1 min';
        }
        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);

        return $hours > 0 ? sprintf('%dh %02dmin', $hours, $minutes % 60) : "{$minutes}min";
    }
}
