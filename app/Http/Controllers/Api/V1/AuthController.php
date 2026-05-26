<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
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
                'regex:/[A-Z]/',  // uppercase
                'regex:/[a-z]/',  // lowercase
                'regex:/[0-9]/',  // digit
                'regex:/[!@#$%^&*]/',  // special character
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

        $token = $user->createToken('auth_token')->plainTextToken;

        $response = response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ]);

        return $response->cookie(
            'auth_token',
            $token,
            60 * 24 * 365, // 1 year
            '/',
            null,
            config('app.env') === 'production',
            true, // httpOnly
            false,
            'lax'
        );
    }

    public function login(Request $request)
    {
        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid login details'], 401);
        }
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ]);

        return $response->cookie(
            'auth_token',
            $token,
            60 * 24 * 365, // 1 year
            '/',
            null,
            config('app.env') === 'production',
            true, // httpOnly
            false,
            'lax'
        );
    }

    public function me(Request $request)
    {
        return response()->json($request->user());
    }

    public function logout(Request $request)
    {
        $request->user()->tokens()->delete();

        $response = response()->json(['message' => 'Logged out']);
        return $response->cookie('auth_token', '', -1);
    }
}
