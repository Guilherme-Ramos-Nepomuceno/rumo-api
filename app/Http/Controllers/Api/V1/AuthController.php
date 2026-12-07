<?php

namespace App\Http\Controllers\Api\V1;

use App\Account\EmailConfirmation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use App\Support\PasswordRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(Request $request, EmailConfirmation $confirmation)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => PasswordRules::rules(),
        ],
            [
                'name.required' => 'Informe seu nome.',
                'email.required' => 'Informe seu e-mail.',
                'email.email' => 'Informe um e-mail válido.',
                'email.unique' => 'Este e-mail já está cadastrado.',
                ...PasswordRules::messages(),
            ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        // A conta nasce com o e-mail por confirmar (ADR-026). Se o envio falhar,
        // a conta fica: a pessoa pede outro código na tela seguinte.
        rescue(fn () => $confirmation->send($user, $user->email, EmailConfirmation::VERIFY));

        return $this->sessionResponse($user);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|string|email|max:255',
            'password' => 'required|string|max:255',
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'E-mail ou senha incorretos.'], 401);
        }

        return $this->sessionResponse($user);
    }

    public function me(Request $request)
    {
        return response()->json($request->user()->summary());
    }

    /** Manda um código para o e-mail da conta, se ele ainda não foi confirmado. */
    public function sendEmailCode(Request $request, EmailConfirmation $confirmation)
    {
        $user = $request->user();
        if ($user->email_verified_at === null) {
            $confirmation->send($user, $user->email, EmailConfirmation::VERIFY);
        }

        return response()->json(['user' => $user->summary()], 202);
    }

    /** Confirma o e-mail da conta com o código que chegou nele. */
    public function verifyEmail(Request $request, EmailConfirmation $confirmation)
    {
        $data = $request->validate(...self::codeRules());
        $user = $request->user();

        if ($user->email_verified_at === null) {
            $email = $confirmation->confirm($user, $data['code'], EmailConfirmation::VERIFY);
            abort_unless($email === $user->email, 422, 'Este código era de outro e-mail. Peça outro.');
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return response()->json(['user' => $user->summary()]);
    }

    /**
     * Regras do código de 6 dígitos, para a confirmação e a troca de e-mail.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function codeRules(): array
    {
        return [
            ['code' => ['required', 'string', 'regex:/^[0-9]{6}$/']],
            ['code.required' => 'Informe o código.', 'code.regex' => 'O código tem 6 números.'],
        ];
    }

    private function sessionResponse(User $user)
    {
        return response()
            ->json([
                'user' => $user->summary(),
            ])
            ->withCookie(app(JwtService::class)->sessionCookie($user));
    }

    public function logout(Request $request)
    {
        app(JwtService::class)->revoke($request->attributes->get('jwt_payload'));

        return response()
            ->json(['message' => 'Logged out'])
            ->withoutCookie('token');
    }

    /**
     * Sai de todos os dispositivos: invalida todos os tokens do usuário,
     * inclusive o desta sessão.
     */
    public function logoutAll(Request $request)
    {
        $request->user()->revokeAllTokens();

        return response()
            ->json(['message' => 'Todas as sessões foram encerradas.'])
            ->withoutCookie('token');
    }
}
