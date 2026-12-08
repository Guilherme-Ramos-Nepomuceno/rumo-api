<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property list<string>|null $focus_areas áreas escolhidas, na ordem (ADR-009)
 * @property Carbon|null $email_verified_at quando o e-mail foi confirmado por código (ADR-026)
 */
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
        'notice_digest' => true,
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
            'notice_digest' => 'boolean',
        ];
    }

    /**
     * O que o front recebe da conta: nome, e-mail e se o e-mail já foi
     * confirmado por código (ADR-026).
     *
     * @return array{name: string, email: string, email_verified: bool}
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified' => $this->email_verified_at !== null,
            // O terminal (ADR-030) só manda a dificuldade se a pessoa anota
            'rate_difficulty' => (bool) $this->rate_difficulty,
        ];
    }

    /**
     * Invalida todos os tokens já emitidos (o "ver" deles deixa de bater).
     */
    public function revokeAllTokens(): void
    {
        $this->increment('token_version');
        // Os do terminal (ADR-030) também: "sair de todos" e a senha nova valem para eles
        $this->terminalTokens()->delete();
    }

    /** @return HasMany<TerminalToken, $this> */
    public function terminalTokens(): HasMany
    {
        return $this->hasMany(TerminalToken::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<Category, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasMany<Counter, $this> */
    public function counters(): HasMany
    {
        return $this->hasMany(Counter::class);
    }

    /** @return HasMany<Habit, $this> */
    public function habits(): HasMany
    {
        return $this->hasMany(Habit::class);
    }

    /** @return HasMany<EnergyLevel, $this> */
    public function energyLevels(): HasMany
    {
        return $this->hasMany(EnergyLevel::class);
    }
}
