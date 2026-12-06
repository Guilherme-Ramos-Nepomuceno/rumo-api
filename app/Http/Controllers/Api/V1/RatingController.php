<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Avaliação ao concluir: se a pessoa dá a nota de dificuldade (PRD-002, fase
 * 2). Desde o PRD-004 (fase 1) não há preferência "a cada 3" nem nota
 * lembrada, e desde a ADR-019 não há satisfação: o interruptor responde
 * "quero ser perguntado?". A coluna rate_satisfaction fica no banco, sem uso.
 */
class RatingController extends Controller
{
    public function preference(Request $request)
    {
        return response()->json($this->settings($request->user()));
    }

    /** Grava só o que veio. Desligar não apaga nota nenhuma. */
    public function updatePreference(Request $request)
    {
        $data = $request->validate([
            'rate_difficulty' => 'required|boolean',
        ]);

        $user = $request->user();
        $user->forceFill(['rate_difficulty' => (bool) $data['rate_difficulty']])->save();

        return response()->json($this->settings($user));
    }

    /** @return array{rate_difficulty: bool} */
    private function settings(User $user): array
    {
        return ['rate_difficulty' => $user->rate_difficulty !== false];
    }
}
