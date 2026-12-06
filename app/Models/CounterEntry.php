<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Um registro num contador (ADR-013). Negativo desfaz. */
class CounterEntry extends Model
{
    use HasUuids;

    protected $fillable = ['counter_id', 'date', 'amount'];

    // date fica como string Y-m-d: é o dia da pessoa, sem fuso
    protected $casts = ['amount' => 'integer'];

    public function counter()
    {
        return $this->belongsTo(Counter::class);
    }
}
