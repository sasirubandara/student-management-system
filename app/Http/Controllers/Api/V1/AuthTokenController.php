<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiCredentialsRejected;
use App\Http\Controllers\Controller;
use App\Services\ApiTokenService;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthTokenController extends Controller
{
    public function store(
        Request $request,
        ApiTokenService $apiTokenService,
        AuditLogger $auditLogger
    ): JsonResponse {
        $credentials = $request->validate([
            'email' => [
                'bail',
                'required',
                'string',
                'max:255',
                'email',
            ],
            'password' => [
                'bail',
                'required',
                'string',
                'max:4096',
            ],
        ]);

        try {
            $token = $apiTokenService->issue(
                $credentials['email'],
                $credentials['password']
            );
        } catch (ApiCredentialsRejected $exception) {
            // The issuance transaction has already unwound, including any locked recheck.
            $auditLogger->recordFailedApiLogin($request->ip());

            throw $exception;
        }

        return response()->json([
            'message' => 'API token issued successfully.',
            'token_type' => 'Bearer',
            'access_token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ], 201);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
    }

    public function destroy(
        Request $request,
        ApiTokenService $apiTokenService
    ): JsonResponse {
        if (! $apiTokenService->revokeCurrent($request->user())) {
            return response()->json([
                'message' => 'A valid API token is required.',
            ], 401);
        }

        return response()->json([
            'message' => 'API token revoked successfully.',
        ]);
    }
}
