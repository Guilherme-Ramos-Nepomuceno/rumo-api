<?php

namespace App\Models;

use App\FocusAreas\FocusAreaCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Category extends Model
{
    use HasFactory, HasUuids;

    /** Categoria do sistema que recebe as tarefas de uma categoria excluída */
    public const FALLBACK_LABEL = 'Outros';

    /**
     * Quadrantes que agrupam as categorias pelo tipo de esforço. Recuperação
     * repõe energia: é o mesmo que is_recovery, que o front antigo ainda manda.
     */
    public const QUADRANTS = ['physical', 'mental', 'social', 'recovery'];

    public const DEFAULT_QUADRANT = 'mental';

    /** Palpite pelo nome (trechos sem acento) e pelo ícone. A mesma tabela vive no front (lib/category-quadrant.ts). */
    private const QUADRANT_WORDS = [
        'recovery' => ['descans', 'lazer', 'medita', 'sono', 'dormir', 'hobby', 'ferias', 'relax', 'respira', 'jogo', 'musica', 'filme', 'serie', 'pausa'],
        'social' => ['famil', 'amig', 'social', 'relacion', 'namor', 'encontro', 'comunidade', 'volunt', 'filho', 'casal'],
        'physical' => ['saude', 'treino', 'academia', 'corrida', 'caminhada', 'agua', 'aliment', 'comida', 'dieta', 'esporte', 'exercicio', 'casa', 'limpeza', 'cozinha', 'bike', 'natacao', 'yoga'],
    ];

    private const QUADRANT_ICONS = [
        'recovery' => ['moon', 'bed', 'coffee', 'gamepad', 'gamepad2', 'music', 'palmtree', 'sofa', 'wind', 'leaf', 'tv', 'film', 'headphones'],
        'social' => ['users', 'usersround', 'baby', 'messagecircle', 'partypopper', 'handheart', 'handshake'],
        'physical' => ['dumbbell', 'heart', 'heartpulse', 'activity', 'droplet', 'droplets', 'apple', 'utensils', 'bike', 'footprints', 'home', 'house', 'salad'],
    ];

    protected $fillable = [
        'user_id',
        'label',
        'icon',
        'color',
        'is_system',
        'is_recovery',
        'quadrant',
    ];

    protected $casts = [
        'id' => 'string',
        'is_system' => 'boolean',
        'is_recovery' => 'boolean',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Toda categoria sai com quadrante, e is_recovery acompanha o quadrante.
        static::saving(function (Category $category) {
            if (! in_array($category->quadrant, self::QUADRANTS, true)) {
                $category->quadrant = $category->is_recovery
                    ? 'recovery'
                    : self::guessQuadrant($category->label, $category->icon);
            }
            $category->is_recovery = $category->quadrant === 'recovery';
        });
    }

    public static function guessQuadrant(?string $label, ?string $icon = null): string
    {
        $text = Str::lower(Str::ascii((string) $label));
        foreach (self::QUADRANT_WORDS as $quadrant => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return $quadrant;
                }
            }
        }

        $iconKey = Str::lower(preg_replace('/[-_\s]+/', '', (string) $icon));
        foreach (self::QUADRANT_ICONS as $quadrant => $icons) {
            if (in_array($iconKey, $icons, true)) {
                return $quadrant;
            }
        }

        return self::DEFAULT_QUADRANT;
    }

    public static function resolveId($idOrSlug)
    {
        if (! $idOrSlug) {
            return null;
        }

        // If it's already a valid UUID, verify it actually exists in the categories table
        // (prevents FK violations from stale/local temporary UUIDs)
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $idOrSlug)) {
            $exists = self::where('id', $idOrSlug)
                ->where(function ($q) {
                    $q->where('user_id', auth()->id())
                        ->orWhere('is_system', true);
                })
                ->exists();

            return $exists ? $idOrSlug : null;
        }

        $mapping = [
            'study' => 'Estudo',
            'estudos' => 'Estudo',
            'work' => 'Trabalho',
            'health' => 'Saúde',
            'training' => 'Treino',
            'leisure' => 'Lazer',
            'water' => 'Água',
            'food' => 'Alimentação',
            'home' => 'Casa',
            'others' => 'Outros',
        ];

        $normalizedKey = mb_strtolower(trim((string) $idOrSlug));
        $mappedLabel = $mapping[$normalizedKey] ?? trim((string) $idOrSlug);

        // Try to find the category for the authenticated user or system categories (case-insensitive)
        $cat = self::whereRaw('LOWER(label) = ?', [mb_strtolower($mappedLabel)])
            ->where(function ($q) {
                $q->where('user_id', auth()->id())
                    ->orWhere('is_system', true);
            })
            ->first();

        return $cat?->id;
    }

    /**
     * Categorias que a pessoa enxerga: as dela e as do sistema.
     * Fonte única para a listagem de categorias.
     */
    public function scopeVisibleTo($query, User $user)
    {
        // Categorias do sistema seguem as áreas de foco (ADR-009): "Outros" sempre;
        // as demais quando uma área ativa as inclui ou quando há tarefa nelas.
        $labels = FocusAreaCatalog::systemCategoryLabels(FocusAreaCatalog::areasOf($user));

        return $query->where(function ($q) use ($user, $labels) {
            $q->where('user_id', $user->id)->orWhere(function ($system) use ($user, $labels) {
                $system->where('is_system', true);
                if ($labels !== null) {
                    $system->where(fn ($v) => $v
                        ->whereIn('label', array_merge($labels, [self::FALLBACK_LABEL]))
                        ->orWhereIn('id', Task::select('category_id')->where('user_id', $user->id)->whereNotNull('category_id')));
                }
            });
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
