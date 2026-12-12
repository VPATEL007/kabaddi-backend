<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Http\Requests\Auth\LoginRequest;

class AuthService implements AuthServiceInterface
{
    public function login(LoginRequest $request): array
    {
        $user = User::firstOrCreate(
            ['phone' => $request->phone],
            ['fcm_token' => $request->fcm_token]
        );

        if ($request->filled('fcm_token')) {
            $user->update(['fcm_token' => $request->fcm_token]);
        }

        // One device per account: logging in ends every earlier session, so the previous
        // device's token stops working and its next API call gets 'unauthenticated'.
        $token = DB::transaction(function () use ($user) {
            $user->tokens()->delete();

            return $user->createToken('mobile-auth')->accessToken;
        });

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    public function refresh()
    {
        try {
            $user = auth('api')->user();

            return response()->json([
                'message' => 'Token status retrieved successfully',
                'data' => [
                    'is_valid' => $user !== null,
                    // Lets the app send an unfinished registration to Create Profile on launch, not only at login.
                    'is_new' => $user !== null && ! $user->hasCompletedProfile(),
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Token status retrieved successfully',
                'data' => [
                    'is_valid' => false,
                    'is_new' => false,
                ],
            ]);
        }
    }

    public function logout(): void
    {
        $user = Auth::user();
        if ($user) {
            $user->tokens->each(function ($token) {
                $token->delete();
            });
        }
    }
}
