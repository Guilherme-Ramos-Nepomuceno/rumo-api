<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Counter;
use App\Models\CounterEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Contadores no Início (ADR-013): a lista com o total de cada dia de um
 * período, configurar, ligar e desligar, criar um personalizado e registrar.
 */
class CounterController extends Controller
{
    // Tempo em segundos: um dia, no máximo
    private const MAX_TIME = 86400;

    private const MAX_AMOUNT = 1000000;

    private const MAX_RANGE_DAYS = 62;

    /**
     * Os contadores da pessoa (ligados e desligados), o total por dia entre from
     * e to e os prontos do catálogo (para Configurações oferecer os que faltam).
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d|required_with:to',
            'to'   => 'nullable|date_format:Y-m-d|required_with:from|after_or_equal:from',
        ]);
        if (isset($data['from']) && Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Período longo demais.']);
        }

        $counters = $this->ordered($request->user());
        $days = isset($data['from']) ? $this->dailyTotals($counters->pluck('id')->all(), $data['from'], $data['to']) : collect();

        return response()->json([
            'data'    => $counters->map(fn (Counter $c) => $this->format($c, $days->get($c->id, collect())->all()))->values(),
            'presets' => collect(config('focus_areas.counters'))
                ->map(fn ($p, $kind) => ['kind' => $kind, 'label' => $p['label'], 'description' => $p['description']])
                ->values(),
        ]);
    }

    /**
     * Pronto (água, leitura): liga o que já existe ou cria sem meta.
     * Personalizado: cria já configurado.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $kind = $request->validate(['kind' => ['required', Rule::in(Counter::KINDS)]])['kind'];

        if ($kind !== 'custom') {
            $existing = Counter::where('user_id', $user->id)->where('kind', $kind)->first();
            if ($existing) {
                $existing->update(['enabled' => true]);

                return response()->json($this->format($existing));
            }

            return response()->json($this->format(self::createPreset($user, $kind)), 201);
        }

        $data = $request->validate($this->configRules(Counter::MEASURES, required: true) + [
            'label' => 'required|string|max:60',
        ]);
        $this->checkConfig($data);

        $counter = Counter::create($data + [
            'user_id'  => $user->id,
            'kind'     => 'custom',
            'position' => self::nextPosition($user),
        ]);

        return response()->json($this->format($counter->fresh()), 201);
    }

    /** Configurar, renomear, ligar ou desligar. Medida, passo e meta andam juntos. */
    public function update(Request $request, Counter $counter)
    {
        Gate::authorize('update', $counter);

        $data = $request->validate($this->configRules($counter->allowedMeasures(), required: false) + [
            'label'   => 'sometimes|string|max:60',
            'enabled' => 'sometimes|boolean',
        ]);

        $merged = array_merge($counter->only(['measure', 'unit_label', 'step', 'daily_goal']), $data);
        if ($merged['measure'] !== 'count') {
            $merged['unit_label'] = null;
            $data['unit_label'] = null;
        }
        if (array_intersect_key($data, array_flip(['measure', 'step', 'daily_goal', 'unit_label'])) !== []) {
            $this->checkConfig($merged);
        }

        $counter->update($data);

        return response()->json($this->format($counter->fresh()));
    }

    /** Apaga o contador e os registros. */
    public function destroy(Counter $counter)
    {
        Gate::authorize('delete', $counter);
        $counter->delete();

        return response()->json(null, 204);
    }

    /** Soma (ou tira, com negativo) no dia. O total do dia nunca fica abaixo de zero. */
    public function addEntry(Request $request, Counter $counter)
    {
        Gate::authorize('update', $counter);

        $data = $request->validate([
            'date'   => 'required|date_format:Y-m-d',
            'amount' => ['required', 'integer', 'not_in:0', 'between:-'.self::MAX_AMOUNT.','.self::MAX_AMOUNT],
        ]);
        if ($counter->daily_goal === null) {
            throw ValidationException::withMessages(['amount' => 'Configure o contador antes de registrar.']);
        }

        $total = DB::transaction(function () use ($counter, $data) {
            // Trava o contador: dois toques ao mesmo tempo somam os dois
            Counter::whereKey($counter->id)->lockForUpdate()->first();
            $current = (int) CounterEntry::where('counter_id', $counter->id)->whereDate('date', $data['date'])->sum('amount');
            if ($current + $data['amount'] < 0) {
                throw ValidationException::withMessages(['amount' => 'Não há tanto registrado nesse dia.']);
            }
            CounterEntry::create(['counter_id' => $counter->id] + $data);

            return $current + $data['amount'];
        });

        return response()->json(['date' => $data['date'], 'total' => $total], 201);
    }

    /** Cria um contador pronto, sem meta (o Início mostra o que ele faz e "Configurar"). */
    public static function createPreset(User $user, string $kind): Counter
    {
        return Counter::create([
            'user_id'  => $user->id,
            'kind'     => $kind,
            'label'    => config("focus_areas.counters.{$kind}.label"),
            'position' => self::nextPosition($user),
        ])->fresh();
    }

    private static function nextPosition(User $user): int
    {
        return (int) Counter::where('user_id', $user->id)->max('position') + 1;
    }

    private function ordered(User $user)
    {
        return Counter::where('user_id', $user->id)->orderBy('position')->orderBy('created_at')->get();
    }

    /** @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection> por contador: [{date, total}] */
    private function dailyTotals(array $ids, string $from, string $to)
    {
        if ($ids === []) {
            return collect();
        }

        return CounterEntry::whereIn('counter_id', $ids)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->selectRaw('counter_id, date, SUM(amount) as total')
            ->groupBy('counter_id', 'date')
            ->orderBy('date')
            ->get()
            ->groupBy('counter_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => [
                'date'  => substr((string) $r->date, 0, 10),
                'total' => (int) $r->total,
            ])->values());
    }

    private function configRules(array $measures, bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'measure'    => [$presence, Rule::in($measures)],
            'unit_label' => 'nullable|string|max:30',
            'step'       => "{$presence}|integer|between:1,".self::MAX_AMOUNT,
            'daily_goal' => "{$presence}|integer|between:1,".self::MAX_AMOUNT,
        ];
    }

    /** Configurado = medida, passo e meta; em "count", com o nome da unidade; tempo cabe num dia. */
    private function checkConfig(array $c): void
    {
        $errors = [];
        foreach (['measure', 'step', 'daily_goal'] as $field) {
            if (empty($c[$field])) {
                $errors[$field] = 'Informe a medida, quanto cada toque soma e a meta do dia.';
            }
        }
        if (($c['measure'] ?? null) === 'count' && blank($c['unit_label'] ?? null)) {
            $errors['unit_label'] = 'Diga o que está contando (passos, comprimidos).';
        }
        if (($c['measure'] ?? null) === 'time' && (($c['step'] ?? 0) > self::MAX_TIME || ($c['daily_goal'] ?? 0) > self::MAX_TIME)) {
            $errors['daily_goal'] = 'O tempo cabe num dia: no máximo 24 horas.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function format(Counter $c, array $days = []): array
    {
        return [
            'id'          => $c->id,
            'kind'        => $c->kind,
            'label'       => $c->label,
            'description' => config("focus_areas.counters.{$c->kind}.description"),
            'measures'    => $c->allowedMeasures(),
            'measure'     => $c->measure,
            'unit_label'  => $c->unit_label,
            'step'        => $c->step,
            'daily_goal'  => $c->daily_goal,
            'configured'  => $c->daily_goal !== null,
            'enabled'     => $c->enabled,
            'days'        => $days,
        ];
    }
}
