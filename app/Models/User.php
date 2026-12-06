<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable;

    // Igual ao default do banco, para valer já no model recém-criado
    protected $attributes = [
        'token_version' => 0,
        'rate_difficulty' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'token_version' => 'integer',
            'focus_areas' => 'array',
            'onboarded_at' => 'datetime',
            'rate_difficulty' => 'boolean',
        ];
    }

    /**
     * Invalida todos os tokens já emitidos (o "ver" deles deixa de bater).
     */
    public function revokeAllTokens(): void
    {
        $this->increment('token_version');
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class);
    }

    public function objectives()
    {
        return $this->hasMany(Objective::class);
    }

    public function counters()
    {
        return $this->hasMany(Counter::class);
    }

    public function habits()
    {
        return $this->hasMany(Habit::class);
    }

    public function energyLevels()
    {
        return $this->hasMany(EnergyLevel::class);
    }
}
