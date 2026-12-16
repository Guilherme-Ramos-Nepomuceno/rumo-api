<?php

namespace App\Account;

use App\Email\EmailGateway;
use App\Email\OutgoingEmail;
use App\Models\EmailCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * E-mail confirmado por código (ADR-026). O código tem 6 dígitos, vale 15
 * minutos e aceita 5 tentativas; pedir outro só depois de um minuto, e o
 * novo apaga o anterior. Fica guardado só o HMAC, e o código nunca volta na
 * resposta nem vai para o log: só para o e-mail, pela porta da ADR-020.
 */
final class EmailConfirmation
{
    /** Confirmar o e-mail da conta (cadastro ou conta antiga). */
    public const VERIFY = 'verify';

    /** Trocar para um e-mail novo, que só vale depois do código. */
    public const CHANGE = 'change';

    private const TTL_MINUTES = 15;

    private const MAX_ATTEMPTS = 5;

    private const RESEND_SECONDS = 60;

    public function __construct(private readonly EmailGateway $emails) {}

    /** Gera um código para o e-mail e envia. */
    public function send(User $user, string $email, string $purpose): void
    {
        $pending = EmailCode::where('user_id', $user->id)->first();
        if ($pending && $pending->created_at->gt(now()->subSeconds(self::RESEND_SECONDS))) {
            throw ValidationException::withMessages(['code' => 'Aguarde um minuto para pedir outro código.']);
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($user, $email, $purpose, $code) {
            EmailCode::where('user_id', $user->id)->delete();
            EmailCode::create([
                'user_id' => $user->id,
                'email' => $email,
                'purpose' => $purpose,
                'code_hash' => self::hash($user->id, $code),
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            ]);
        });

        $this->emails->send(new OutgoingEmail(
            to: $email,
            subject: $purpose === self::CHANGE ? 'Confirme seu novo e-mail no Rumo' : 'Confirme seu e-mail no Rumo',
            view: 'codigo',
            data: ['code' => $code, 'minutes' => self::TTL_MINUTES, 'change' => $purpose === self::CHANGE],
            kind: 'codigo',
        ));
    }

    /**
     * Confere o código e o gasta. Devolve o e-mail que ele confirma.
     *
     * @throws ValidationException código errado, vencido ou sem tentativas
     */
    public function confirm(User $user, string $code, string $purpose): string
    {
        $pending = EmailCode::where('user_id', $user->id)->where('purpose', $purpose)->first();

        if (! $pending || $pending->expires_at->isPast()) {
            throw ValidationException::withMessages(['code' => 'Este código venceu. Peça outro.']);
        }
        if ($pending->attempts >= self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages(['code' => 'Muitas tentativas. Peça outro código.']);
        }
        if (! hash_equals($pending->code_hash, self::hash($user->id, $code))) {
            $pending->increment('attempts');
            throw ValidationException::withMessages(['code' => 'Código incorreto.']);
        }

        $pending->delete();

        return $pending->email;
    }

    private static function hash(string $userId, string $code): string
    {
        return hash_hmac('sha256', $userId.'|'.$code, (string) config('app.key'));
    }
}
