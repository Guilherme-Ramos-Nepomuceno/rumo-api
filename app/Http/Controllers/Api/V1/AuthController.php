<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => [
                'required',
                'string',
                'min:12',
                'regex:/[A-Z]/',
                'regex:/[a-z]/',
                'regex:/[0-9]/',
                'regex:/[!@#$%^&*]/',
            ],
        ],
        [
            'password.min' => 'Password must be at least 12 characters',
            'password.regex' => 'Password must contain uppercase, lowercase, number, and special character (!@#$%^&*)',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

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
        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid login details'], 401);
        }

        $token = app(JwtService::class)->encode($user->id);

        return $this->tokenResponse($token, $user);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        return response()->json(['name' => $user->name, 'email' => $user->email]);
    }

    private function tokenResponse(string $token, User $user)
    {
        return response()
            ->json([
                'token' => $token,
                'user'  => ['name' => $user->name, 'email' => $user->email],
            ])
            ->cookie('token', $token, 60 * 24 * 7, '/', null,
                     config('app.env') === 'production', true, false, 'lax');
    }

    public function logout(Request $request)
    {
        return response()
            ->json(['message' => 'Logged out'])
            ->withoutCookie('token');
    }
}
