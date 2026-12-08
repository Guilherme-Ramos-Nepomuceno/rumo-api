<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TerminalToken;
use App\Terminal\Terminal;
use Illuminate\Http\Request;

/**
 * Os tokens do terminal da pessoa (ADR-030), em Configurações > Terminal:
 * o nome do aparelho, o último uso, o escopo e os projetos, e o botão de
 * revogar. Revogar apaga a linha: a próxima chamada do terminal já leva 401.
 */
class TerminalTokenController extends Controller
{
    public function index(Request $request)
    {
        $tokens = $request->user()->terminalTokens()
            ->with('projects:id,title')
            ->latest()
            ->get()
            ->map(fn (TerminalToken $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'scope' => $t->scope,
                'all_projects' => $t->all_projects,
                'projects' => $t->projects->map(fn (Project $p) => ['id' => $p->id, 'title' => $p->title])->values(),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'created_at' => $t->created_at->toIso8601String(),
            ]);

        return response()->json(['data' => $tokens->values()]);
    }

    public function destroy(Request $request, string $token)
    {
        $found = $request->user()->terminalTokens()->whereKey($token)->first();
        abort_if($found === null, 404);
        $found->delete();

        return response()->noContent();
    }

    /** `rumo logout`: o terminal revoga o próprio token. */
    public function logout()
    {
        Terminal::current()?->delete();

        return response()->noContent();
    }
}
