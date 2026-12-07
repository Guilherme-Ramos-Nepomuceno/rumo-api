<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\Request;

/**
 * Avisos do sino (ADR-026): os 30 mais recentes da pessoa e quantos ela ainda
 * não viu. Abrir a lista marca todos como vistos. Quem cria é o Notifier.
 * O resumo diário por e-mail (notices:digest) pode ser desligado aqui.
 */
class NoticeController extends Controller
{
    private const LIMIT = 30;

    public function index(Request $request)
    {
        $mine = Notice::where('user_id', $request->user()->id);

        $notices = (clone $mine)->latest()->limit(self::LIMIT)->get();

        return response()->json([
            'data' => $notices->map(fn (Notice $n) => [
                'id' => $n->id,
                'kind' => $n->kind,
                'text' => $n->text,
                'link' => $n->link,
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at->toIso8601String(),
            ])->values(),
            'unread_count' => (clone $mine)->whereNull('read_at')->count(),
        ]);
    }

    public function readAll(Request $request)
    {
        Notice::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(null, 204);
    }

    public function settings(Request $request)
    {
        return response()->json(['digest' => $request->user()->notice_digest]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate(['digest' => 'required|boolean']);
        $request->user()->forceFill(['notice_digest' => $data['digest']])->save();

        return response()->json(['digest' => $request->user()->notice_digest]);
    }
}
