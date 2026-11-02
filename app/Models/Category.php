<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasFactory, HasUuids;

    /** Categoria do sistema que recebe as tarefas de uma categoria excluída */
    public const FALLBACK_LABEL = 'Outros';

    protected $fillable = [
        'user_id',
        'label',
        'icon',
        'color',
        'is_system',
    ];

    protected $casts = [
        'id' => 'string',
        'is_system' => 'boolean',
    ];

    public static function resolveId($idOrSlug)
    {
        if (!$idOrSlug) return null;
        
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
            'work' => 'Trabalho',
            'health' => 'Saúde',
            'training' => 'Treino',
            'leisure' => 'Lazer',
            'water' => 'Água',
            'food' => 'Alimentação',
            'home' => 'Casa',
            'others' => 'Outros'
        ];

        $mappedLabel = $mapping[$idOrSlug] ?? $idOrSlug;
        
        // Try to find the category for the authenticated user or system categories
        $cat = self::where('label', $mappedLabel)
            ->where(function($q) {
                $q->where('user_id', auth()->id())
                  ->orWhere('is_system', true);
            })
            ->first();
            
        return $cat?->id;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }
}
