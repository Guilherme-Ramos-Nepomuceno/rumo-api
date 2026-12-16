<?php

namespace App\Terminal;

use App\Access\WorkAccess;
use App\Models\TerminalLogin;
use App\Models\TerminalToken;
use App\Models\User;
use App\Notices\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * O terminal (ADR-030). `rumo login` abre um pedido com um código curto; a
 * pessoa confere o código no navegador e aprova, escolhendo o escopo e os
 * projetos; o terminal troca o pedido pelo token, uma vez. Nenhuma senha
 * passa pelo terminal, e o token só vale fora do navegador
 * (App\Http\Middleware\JwtAuthenticate).
 *
 * O token sem todos os projetos alcança só os da lista: quem lê o limite é
 * WorkAccess, por `projectLimit()`, então a regra de quem vê continua numa
 * função só.
 */
final class Terminal
{
    /** Começo de todo token do terminal: é por ele que a API sabe que não é sessão do navegador. */
    public const PREFIX = 'rumo_';

    /** Minutos para aprovar o pedido no navegador. */
    public const LOGIN_MINUTES = 10;

    /** Segundos entre uma consulta e outra do terminal enquanto espera. */
    public const POLL_SECONDS = 5;

    /** Dias sem uso até o token deixar de valer sozinho. */
    public const IDLE_DAYS = 90;

    /** Letras do código: sem vogais (não forma palavra) e sem as que se confundem. */
    private const CODE_LETTERS = 'BCDFGHJKLMNPQRSTVWXZ';

    private const ATTRIBUTE = 'terminal_token';

    /**
     * Abre o pedido. O `device_code` só o terminal recebe; no banco fica o hash.
     *
     * @return array{device_code: string, user_code: string, expires_in: int, interval: int, verification_url: string}
     */
    public static function start(string $deviceName): array
    {
        // Pedido de mais de um dia já não serve nem para conferir
        TerminalLogin::where('expires_at', '<', now()->subDay())->delete();

        $deviceCode = Str::random(48);
        $userCode = self::freeUserCode();

        TerminalLogin::create([
            'device_name' => self::deviceName($deviceName),
            'user_code' => $userCode,
            'device_code_hash' => hash('sha256', $deviceCode),
            'expires_at' => now()->addMinutes(self::LOGIN_MINUTES),
        ]);

        return [
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'expires_in' => self::LOGIN_MINUTES * 60,
            'interval' => self::POLL_SECONDS,
            'verification_url' => rtrim((string) config('app.front_url'), '/').'/terminal?codigo='.$userCode,
        ];
    }

    /** O pedido à espera para o código digitado, ou null (vencido, já usado ou inexistente). */
    public static function pending(string $userCode): ?TerminalLogin
    {
        $login = TerminalLogin::where('user_code', self::normalizeCode($userCode))->first();

        return $login && $login->isPending() ? $login : null;
    }

    /**
     * A pessoa aprova no navegador. Com `$projectIds`, o token alcança só esses
     * projetos, e todos precisam ser dela.
     *
     * @param  list<string>|null  $projectIds  null = todos os projetos
     */
    public static function approve(TerminalLogin $login, User $user, string $scope, ?array $projectIds): void
    {
        if ($projectIds !== null) {
            $projectIds = array_values(array_unique($projectIds));
            $mine = WorkAccess::projects($user)->whereIn('id', $projectIds)->count();
            if ($projectIds === [] || $mine !== count($projectIds)) {
                throw ValidationException::withMessages(['projects' => 'Escolha ao menos um projeto seu.']);
            }
        }

        $login->update([
            'user_id' => $user->id,
            'scope' => $scope,
            'all_projects' => $projectIds === null,
            'project_ids' => $projectIds,
            'approved_at' => now(),
        ]);
    }

    public static function deny(TerminalLogin $login, User $user): void
    {
        $login->update(['user_id' => $user->id, 'denied_at' => now()]);
    }

    /**
     * O terminal pergunta se já pode entrar. Aprovado, recebe o token uma vez
     * só: o pedido fica usado, e a próxima pergunta não acha mais nada.
     *
     * @return array{status: string, token?: string, name?: string, scope?: string}
     */
    public static function poll(string $deviceCode): array
    {
        return DB::transaction(function () use ($deviceCode) {
            $login = TerminalLogin::where('device_code_hash', hash('sha256', $deviceCode))->lockForUpdate()->first();

            if (! $login || $login->consumed_at !== null) {
                return ['status' => 'expired'];
            }
            if ($login->denied_at !== null) {
                return ['status' => 'denied'];
            }
            if ($login->approved_at === null) {
                return ['status' => $login->expires_at->isFuture() ? 'pending' : 'expired'];
            }

            $plain = self::PREFIX.Str::random(40);
            $token = TerminalToken::create([
                'user_id' => $login->user_id,
                'name' => $login->device_name,
                'token_hash' => hash('sha256', $plain),
                'scope' => $login->scope,
                'all_projects' => $login->all_projects,
            ]);
            if (! $login->all_projects) {
                $token->projects()->attach($login->project_ids ?? []);
            }
            $login->update(['consumed_at' => now()]);

            /** @var User $user */
            $user = $login->user;
            Notifier::notify($user, 'terminal', "Novo acesso pelo terminal: {$token->name}. Não foi você? Revogue em Configurações > Terminal.", '/configuracoes');

            return ['status' => 'approved', 'token' => $plain, 'name' => $user->name, 'scope' => $token->scope];
        });
    }

    /** O token do texto, se vale: existe e foi usado nos últimos IDLE_DAYS dias. */
    public static function find(string $plain): ?TerminalToken
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        $token = TerminalToken::where('token_hash', hash('sha256', $plain))->first();
        if (! $token) {
            return null;
        }

        $lastUse = $token->last_used_at ?? $token->created_at;
        if ($lastUse->lt(now()->subDays(self::IDLE_DAYS))) {
            $token->delete();

            return null;
        }

        // Uma escrita por minuto basta para "último uso"
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $token;
    }

    /**
     * O pedido veio de um navegador: pelo proxy do front (que manda o segredo),
     * com o cookie da sessão ou com `Origin`, que o navegador põe em toda
     * chamada de outro site e o terminal não manda. O token do terminal não
     * vale aí. (`Sec-Fetch-Mode` não serve: o fetch do Node também manda.)
     */
    public static function fromBrowser(Request $request): bool
    {
        return $request->headers->has('X-Rumo-Proxy-Secret')
            || $request->headers->has('Origin')
            || $request->cookies->has('token');
    }

    public static function enter(Request $request, TerminalToken $token): void
    {
        $request->attributes->set(self::ATTRIBUTE, $token);
    }

    /** O token do terminal deste pedido, se a pessoa entrou por um. */
    public static function current(): ?TerminalToken
    {
        $token = request()->attributes->get(self::ATTRIBUTE);

        return $token instanceof TerminalToken ? $token : null;
    }

    /**
     * Os projetos que o token deste pedido alcança, se ele não alcança todos.
     * Vale só para a pessoa do token: os outros membros não são limitados.
     *
     * @return list<string>|null null = sem limite
     */
    public static function projectLimit(User $user): ?array
    {
        $token = self::current();
        if (! $token || $token->all_projects || $token->user_id !== $user->id) {
            return null;
        }

        /** @var list<string> $ids */
        $ids = $token->projects()->pluck('projects.id')->all();

        return $ids;
    }

    /** "terminal" quando quem age é a pessoa do token deste pedido. */
    public static function via(?User $user): ?string
    {
        $token = self::current();

        return $token && $user && $token->user_id === $user->id ? 'terminal' : null;
    }

    public static function normalizeCode(string $code): string
    {
        $letters = preg_replace('/[^A-Z]/', '', mb_strtoupper($code)) ?? '';

        return strlen($letters) === 8 ? substr($letters, 0, 4).'-'.substr($letters, 4) : $letters;
    }

    private static function freeUserCode(): string
    {
        do {
            $letters = '';
            for ($i = 0; $i < 8; $i++) {
                $letters .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
            }
            $code = substr($letters, 0, 4).'-'.substr($letters, 4);
        } while (TerminalLogin::where('user_code', $code)->exists());

        return $code;
    }

    private static function deviceName(string $name): string
    {
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? '');

        return mb_substr($clean !== '' ? $clean : 'Terminal', 0, 60);
    }
}
