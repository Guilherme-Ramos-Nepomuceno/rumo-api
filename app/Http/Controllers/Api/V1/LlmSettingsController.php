<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Llm\ProviderModels;
use App\Models\LlmSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

/**
 * Chave e modelo do LLM escolhidos pela própria pessoa.
 * A chave é gravada criptografada e nunca volta na resposta: só o indicador has_key.
 */
class LlmSettingsController extends Controller
{
    public function __construct(private ProviderModels $providerModels)
    {
    }

    public function show(Request $request)
    {
        $userId = (string) $request->user()->id;

        return response()->json($this->format($userId, LlmSetting::where('user_id', $userId)->first()));
    }

    public function update(Request $request)
    {
        $providers = array_keys(config('rumo.llm.providers'));

        $data = $request->validate([
            'provider' => ['required', Rule::in($providers)],
            'model'    => ['required', 'string', 'max:120'],
            // Ausente: mantém a chave atual. Vazia: remove a chave.
            'api_key'  => 'sometimes|nullable|string|max:255',
        ]);

        $userId = (string) $request->user()->id;
        $setting = LlmSetting::firstOrNew(['user_id' => $userId]);

        $plainKey = null;
        if (array_key_exists('api_key', $data)) {
            $plainKey = $data['api_key'] ? trim($data['api_key']) : null;
        } elseif ($setting->api_key_encrypted) {
            $plainKey = Crypt::decryptString($setting->api_key_encrypted);
        }

        // Ao salvar a chave (ou atualizar com chave ativa), busca modelos dinâmicos e guarda em cache 24h
        $models = $plainKey
            ? $this->providerModels->refresh($userId, $data['provider'], $plainKey)
            : $this->providerModels->forUser($userId, $data['provider']);

        $fallback = config("rumo.llm.providers.{$data['provider']}.models", []);
        $allowed = array_values(array_unique(array_merge($models, $fallback)));

        if (!in_array($data['model'], $allowed, true)) {
            return response()->json(['message' => 'Modelo indisponível para este provedor.', 'models' => $allowed], 422);
        }

        $setting->provider = $data['provider'];
        $setting->model = $data['model'];

        if (array_key_exists('api_key', $data)) {
            $setting->api_key_encrypted = $plainKey ? Crypt::encryptString($plainKey) : null;
        }

        $setting->save();

        return response()->json($this->format($userId, $setting));
    }

    private function format(string $userId, ?LlmSetting $setting): array
    {
        $provider = $setting?->provider ?? 'anthropic';

        return [
            'provider'  => $provider,
            'model'     => $setting?->model,
            'has_key'   => (bool) $setting?->api_key_encrypted,
            'providers' => collect(config('rumo.llm.providers'))
                ->map(fn ($p, $key) => [
                    'label'  => $p['label'],
                    'models' => $this->providerModels->forUser($userId, (string) $key),
                ])
                ->all(),
        ];
    }
}
