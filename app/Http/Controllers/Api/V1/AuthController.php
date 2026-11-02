<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => [
                'required',
                'string',
                'min:12',
                'max:255',
                'regex:/[A-Z]/',
                'regex:/[a-z]/',
                'regex:/[0-9]/',
                'regex:/[!@#$%^&*]/',
            ],
        ],
        [
            'name.required' => 'Informe seu nome.',
            'email.required' => 'Informe seu e-mail.',
            'email.email' => 'Informe um e-mail válido.',
            'email.unique' => 'Este e-mail já está cadastrado.',
            'password.required' => 'Informe uma senha.',
            'password.min' => 'A senha deve ter pelo menos 12 caracteres.',
            'password.regex' => 'A senha deve ter letra maiúscula, minúscula, número e caractere especial (!@#$%^&*).',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        $token = app(JwtService::class)->encode($user->id);

        return $this->tokenResponse($token, $user);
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

        $token = app(JwtService::class)->encode($user->id);

        return $this->tokenResponse($token, $user);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        return response()->json(['name' => $user->name, 'email' => $user->email]);
    }

    /**
     * O token vai só no cookie HttpOnly — nunca no corpo — para que nenhum
     * JavaScript (nem um XSS) consiga lê-lo.
     */
    private function tokenResponse(string $token, User $user)
    {
        return response()
            ->json([
                'user' => ['name' => $user->name, 'email' => $user->email],
            ])
            ->cookie('token', $token, intdiv(config('jwt.ttl'), 60), '/', null,
                     config('app.env') === 'production', true, false, 'lax');
    }

    public function logout(Request $request)
    {
        app(JwtService::class)->revoke($request->attributes->get('jwt_payload'));

        return response()
            ->json(['message' => 'Logged out'])
            ->withoutCookie('token');
    }
}
