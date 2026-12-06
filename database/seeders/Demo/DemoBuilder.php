<?php

namespace Database\Seeders\Demo;

use App\FocusAreas\FocusAreaCatalog;
use App\Http\Controllers\Api\V1\CounterController;
use App\Models\Category;
use App\Models\Counter;
use App\Models\EnergyLevel;
use App\Models\Habit;
use App\Models\Objective;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Monta os dados de uma pessoa de demonstração (DemoSeeder).
 *
 * Toda data é relativa a hoje, no fuso de São Paulo: rodar o seeder de novo
 * recria a pessoa e as telas continuam com hoje, atrasadas e histórico.
 * O sorteio usa semente fixa por e-mail, então cada rodada gera os mesmos dados.
 *
 * Tempos seguem o app: estimated_time e elapsed_time em segundos.
 */
final class DemoBuilder
{
    public const TIMEZONE = 'America/Sao_Paulo';

    private const DIFFICULTIES = ['very-easy', 'easy', 'medium', 'hard', 'very-hard'];

    // Padrão de check-ins, um caractere por dia: m, s, f (feito) e x (não fiz); "." = sem registro
    private const CHECKIN_VERSIONS = ['m' => 'min', 's' => 'std', 'f' => 'full', 'x' => 'skip'];

    private Carbon $today;

    private int $order = 0;

    private function __construct(public readonly User $user)
    {
        $this->today = Carbon::now(self::TIMEZONE)->startOfDay();
        mt_srand(crc32($user->email));
    }

    /**
     * Cria a pessoa como se ela tivesse escolhido as áreas em /boas-vindas:
     * mesmas categorias, contadores e preferência de avaliação do FocusAreaController.
     *
     * @param  array<int, string>  $areas
     */
    public static function person(string $name, string $email, string $password, array $areas): self
    {
        $user = User::create(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->forceFill([
            'focus_areas'       => $areas,
            'onboarded_at'      => now()->subDays(60),
            'email_verified_at' => now(),
        ])->save();

        $existing = Category::where('is_system', true)->pluck('label')->all();
        foreach (FocusAreaCatalog::categoriesToCreate($areas, $existing) as $category) {
            $user->categories()->create($category + ['color' => '#94a3b8']);
        }
        foreach (FocusAreaCatalog::counterKinds($areas) as $kind) {
            CounterController::createPreset($user, $kind);
        }

        return new self($user);
    }

    // ── Datas ────────────────────────────────────────────────────────────────

    /** Início do dia, relativo a hoje (negativo = passado). */
    public function day(int $offset): Carbon
    {
        return $this->today->copy()->addDays($offset);
    }

    public function date(int $offset): string
    {
        return $this->day($offset)->toDateString();
    }

    // ── Categorias ───────────────────────────────────────────────────────────

    /** Categoria criada pela pessoa; a cor exibida é a do quadrante (ADR-008). */
    public function addCategory(string $label, string $icon, string $quadrant): void
    {
        $this->user->categories()->create(['label' => $label, 'icon' => $icon, 'quadrant' => $quadrant, 'color' => '#94a3b8']);
    }

    /** Id da categoria pelo nome: primeiro as da pessoa, depois as do sistema. */
    public function category(string $label): string
    {
        $id = Category::where('label', $label)
            ->where(fn ($q) => $q->where('user_id', $this->user->id)->orWhere('is_system', true))
            ->orderByRaw('user_id is null')
            ->value('id');

        return $id ?? throw new RuntimeException("Categoria de demonstração inexistente: {$label}");
    }

    // ── Tarefas ──────────────────────────────────────────────────────────────

    /**
     * Tarefa aberta. Atalhos em $a: day (início, relativo a hoje), due (prazo),
     * category (nome), minutes (estimativa). O resto vai direto para a tarefa.
     *
     * Subtarefa: [title, minutes, done?, done_criteria?].
     */
    public function task(string $title, array $a = [], array $subtasks = []): Task
    {
        $start = $this->day($a['day'] ?? 0);
        $due = $this->day($a['due'] ?? $a['day'] ?? 0);
        $tracksTime = $a['tracks_time'] ?? true;
        // Em andamento com cronômetro: começou há pouco (sem início, o cronômetro não tem de onde contar)
        if (($a['status'] ?? null) === 'in-progress' && $tracksTime && ! isset($a['active_started_at'])) {
            $a['active_started_at'] = now()->subMinutes(10)->utc();
        }

        $task = $this->user->tasks()->create(array_merge([
            'title'          => $title,
            'category_id'    => isset($a['category']) ? $this->category($a['category']) : null,
            'status'         => 'pending',
            'start_date'     => $start->copy()->utc(),
            'end_date'       => $due->copy()->utc(),
            'order'          => $this->order++,
            'tracks_time'    => $tracksTime,
            'estimated_time' => $tracksTime ? ($a['minutes'] ?? 30) * 60 : 0,
        ], Arr::except($a, ['day', 'due', 'category', 'minutes'])));

        $this->addSubtasks($task, $subtasks);

        return $task;
    }

    /**
     * Tarefa concluída $daysAgo dias atrás. Sem elapsed_time, usa a estimativa
     * com uma variação; sem avaliação em $a, sorteia uma (uma em cinco fica sem nota).
     */
    public function done(string $title, int $daysAgo, array $a = [], array $subtasks = []): Task
    {
        $completedAt = $this->day(-$daysAgo)->setTime($a['hour'] ?? mt_rand(8, 20), mt_rand(0, 59));
        $tracksTime = $a['tracks_time'] ?? true;
        $minutes = $a['minutes'] ?? 30;
        $difficulty = $a['difficulty'] ?? 'medium';

        $a = array_merge(
            $this->rating($difficulty),
            [
                'day'               => -$daysAgo,
                'status'            => 'completed',
                'progress'          => 100,
                'completed_at'      => $completedAt->copy()->utc(),
                'elapsed_time'      => $tracksTime ? (int) round($minutes * 60 * mt_rand(75, 140) / 100) : 0,
            ],
            Arr::except($a, ['hour', 'difficulty']),
        );
        $subtasks = array_map(fn ($s) => $s + ['done' => true], $subtasks);

        return $this->task($title, $a, $subtasks);
    }

    /**
     * Uma rodada de concluídas por dia nos últimos $days dias, sorteadas de $templates.
     * Cada modelo: [title, category, minutes, difficulty, ...campos da tarefa].
     */
    public function history(array $templates, int $days, int $minPerDay, int $maxPerDay): void
    {
        for ($ago = $days; $ago >= 1; $ago--) {
            $weekend = $this->day(-$ago)->isWeekend();
            $count = mt_rand($minPerDay, $maxPerDay) - ($weekend ? 1 : 0);
            foreach (Arr::random($templates, max(0, min($count, count($templates))), false) as $t) {
                [$title, $category, $minutes, $difficulty] = $t;
                $this->done($title, $ago, ['category' => $category, 'minutes' => $minutes, 'difficulty' => $difficulty] + Arr::except($t, [0, 1, 2, 3]));
            }
        }
    }

    /** @param array<int, Task> $tasks */
    public function objective(string $title, array $a, array $tasks): Objective
    {
        $objective = $this->user->objectives()->create(array_merge([
            'title'       => $title,
            'category_id' => isset($a['category']) ? $this->category($a['category']) : null,
            'target_date' => isset($a['target']) ? $this->day($a['target'])->utc() : null,
            'status'      => 'active',
        ], Arr::except($a, ['category', 'target'])));

        $objective->tasks()->attach(array_map(fn (Task $t) => $t->id, $tasks));
        $objective->recalculateProgress();

        return $objective;
    }

    // ── Hábitos ──────────────────────────────────────────────────────────────

    /**
     * Hábito com check-ins (PRD-004, fase 4: ativo ou pausado, sem tarefa). $pattern
     * termina em hoje: "ssmxs." são seis dias, o último é hoje. 'paused' => true
     * cria o hábito pausado.
     */
    public function habit(array $a, string $pattern = ''): Habit
    {
        // Sem "started" e sem check-ins, conta desde hoje
        $started = $a['started'] ?? ($pattern === '' ? 0 : strlen($pattern) - 1);
        $habit = $this->user->habits()->create(array_merge([
            'start_date' => $this->date(-$started),
            'paused_at'  => ($a['paused'] ?? false) ? now() : null,
        ], Arr::except($a, ['started', 'paused'])));

        foreach ($this->patternDays($pattern) as $ago => $char) {
            $version = self::CHECKIN_VERSIONS[$char];
            // O check-in não tem nota (ADR-019)
            $habit->checkins()->create(['date' => $this->date(-$ago), 'version' => $version]);
        }

        return $habit;
    }

    // ── Contadores e energia ─────────────────────────────────────────────────

    /**
     * Configura o contador pronto da área (ou cria um personalizado) e registra os toques:
     * $taps[0] é hoje, $taps[1] ontem... Um registro por toque, como o app (ADR-013).
     */
    public function counter(string $kind, array $config, array $taps): Counter
    {
        $counter = $kind === 'custom'
            ? Counter::create($config + ['user_id' => $this->user->id, 'kind' => 'custom', 'position' => (int) Counter::where('user_id', $this->user->id)->max('position') + 1])
            : (Counter::where('user_id', $this->user->id)->where('kind', $kind)->first() ?? CounterController::createPreset($this->user, $kind));
        $counter->update($config);

        foreach ($taps as $ago => $count) {
            for ($i = 0; $i < $count; $i++) {
                $counter->entries()->create(['date' => $this->date(-$ago), 'amount' => $counter->step]);
            }
        }

        return $counter;
    }

    /** Toques sorteados por dia, com hoje fixo. @return array<int, int> */
    public function taps(int $days, int $min, int $max, int $today): array
    {
        $taps = [$today];
        for ($ago = 1; $ago < $days; $ago++) {
            $taps[] = mt_rand($min, $max);
        }

        return $taps;
    }

    /** Energia do dia (PRD-004, fase 3): a maioria normal, alguns dias de pouca ou boa; hoje ainda sem resposta. */
    public function energy(int $days): void
    {
        for ($ago = $days; $ago >= 1; $ago--) {
            $roll = mt_rand(1, 10);
            EnergyLevel::create([
                'user_id' => $this->user->id,
                'date'    => $this->date(-$ago),
                'level'   => $roll <= 2 ? 'low' : ($roll >= 9 ? 'good' : 'normal'),
            ]);
        }
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /** @return array<int, string> dias atrás => caractere, sem os dias sem registro */
    private function patternDays(string $pattern): array
    {
        $days = [];
        $last = strlen($pattern) - 1;
        foreach (str_split($pattern) as $i => $char) {
            if ($char !== '.' && $char !== '') {
                $days[$last - $i] = $char;
            }
        }

        return $days;
    }

    /**
     * Avaliação do que aconteceu ao concluir (PRD-004, fase 1): sem notas
     * esperadas, e só a dificuldade (ADR-019). Parte das conclusões fica sem
     * nota, como quem pula a avaliação.
     */
    private function rating(string $difficulty): array
    {
        if (mt_rand(1, 100) > 80) {
            return ['actual_difficulty' => null, 'rating_source' => null];
        }

        $index = array_search($difficulty, self::DIFFICULTIES, true);

        return [
            'actual_difficulty' => self::DIFFICULTIES[max(0, min(4, $index + mt_rand(-1, 1)))],
            'rating_source'     => 'asked',
        ];
    }

    private function addSubtasks(Task $task, array $subtasks): void
    {
        if ($subtasks === []) {
            return;
        }

        $completedAt = $task->completed_at ?? now();
        $done = 0;
        foreach ($subtasks as $i => $s) {
            $isDone = $s['done'] ?? false;
            $done += $isDone ? 1 : 0;
            $task->subtasks()->create(array_merge([
                'title'          => $s[0],
                'estimated_time' => ($s[1] ?? 10) * 60,
                'elapsed_time'   => $isDone ? ($s[1] ?? 10) * 60 : 0,
                'completed'      => $isDone,
                'completed_at'   => $isDone ? $completedAt : null,
                'order'          => $i,
            ], Arr::except($s, [0, 1, 'done'])));
        }

        if ($task->status !== 'completed') {
            $task->update(['progress' => (int) round($done / count($subtasks) * 100), 'current_subtask_index' => min($done, count($subtasks) - 1)]);
        }
    }
}
