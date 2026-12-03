<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IssueAppTokenRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class AuthTokenController extends Controller
{
    /**
     * Issue a Sanctum bearer token for the external application account.
     */
    public function store(IssueAppTokenRequest $request): JsonResponse
    {
        if (! $request->credentialsMatch()) {
            return response()->json([
                'message' => 'Invalid credentials.',
            ], 401);
        }

        $user = User::firstOrCreate(
            ['email' => 'api@absensi_lab.test'],
            [
                'name' => 'API Service',
                'password' => Str::random(40),
            ],
        );

        $token = $user->createToken('app-token');

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
        ]);
    }
}
