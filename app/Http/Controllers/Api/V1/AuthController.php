<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use App\Support\PasswordRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(Request $request)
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
        $user = $request->user();

        return response()->json(['name' => $user->name, 'email' => $user->email]);
    }

    private function sessionResponse(User $user)
    {
        return response()
            ->json([
                'user' => ['name' => $user->name, 'email' => $user->email],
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
