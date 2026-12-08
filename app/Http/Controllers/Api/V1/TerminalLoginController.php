<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TerminalLogin;
use App\Models\TerminalToken;
use App\Terminal\Terminal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `rumo login` (ADR-030). O terminal abre o pedido e pergunta se já pode
 * entrar (sem login, limitado por IP); a pessoa, no navegador, confere o
 * código e aprova ou recusa. O código vai sempre no corpo, nunca na URL da
 * API (ADR-022).
 */
class TerminalLoginController extends Controller
{
    public function start(Request $request)
    {
        $data = $request->validate(['device_name' => 'nullable|string|max:120']);

        return response()->json(Terminal::start($data['device_name'] ?? 'Terminal'), 201);
    }

    /** 200 com o token quando aprovado; 202 enquanto espera; 403 recusado; 410 vencido ou já usado. */
    public function poll(Request $request)
    {
        $data = $request->validate(['device_code' => 'required|string|max:100']);
        $result = Terminal::poll($data['device_code']);

        return match ($result['status']) {
            'approved' => response()->json($result),
            'pending' => response()->json($result, 202),
            'denied' => response()->json(['status' => 'denied', 'message' => 'O pedido foi recusado no navegador.'], 403),
            default => response()->json(['status' => 'expired', 'message' => 'O código venceu. Rode rumo login de novo.'], 410),
        };
    }

    /** O que o navegador mostra antes de aprovar: o nome do aparelho e quando o pedido foi feito. */
    public function lookup(Request $request)
    {
        $login = $this->pending($request);

        return response()->json([
            'user_code' => $login->user_code,
            'device_name' => $login->device_name,
            'created_at' => $login->created_at->toIso8601String(),
            'expires_at' => $login->expires_at->toIso8601String(),
        ]);
    }

    public function approve(Request $request)
    {
        $login = $this->pending($request);
        $data = $request->validate([
            'scope' => ['required', Rule::in([TerminalToken::READ, TerminalToken::WRITE])],
            // null = todos os projetos; uma lista = só esses
            'projects' => 'nullable|array|max:200',
            'projects.*' => 'uuid',
        ]);

        Terminal::approve($login, $request->user(), $data['scope'], $data['projects'] ?? null);

        return response()->json(['message' => 'Aprovado. Pode voltar ao terminal.']);
    }

    public function deny(Request $request)
    {
        Terminal::deny($this->pending($request), $request->user());

        return response()->json(['message' => 'Pedido recusado.']);
    }

    private function pending(Request $request): TerminalLogin
    {
        $data = $request->validate(['code' => 'required|string|max:20']);
        $login = Terminal::pending($data['code']);
        abort_if($login === null, 404, 'Código não encontrado ou vencido. Confira o que o terminal mostra.');

        return $login;
    }
}
