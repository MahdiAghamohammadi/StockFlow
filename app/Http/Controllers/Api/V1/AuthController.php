<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthenticationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, AuthenticationService $auth): JsonResponse
    {
        return $this->issuedToken($auth->register($request->safe()->only(['name', 'email', 'password'])), 201);
    }

    public function login(LoginRequest $request, AuthenticationService $auth): JsonResponse
    {
        return $this->issuedToken($auth->login($request->validated('email'), $request->validated('password')));
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user()->load(['roles.permissions', 'permissions']));
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if (! $request->bearerToken() || ! $token instanceof PersonalAccessToken) {
            throw ValidationException::withMessages(['token' => 'Bearer token authentication is required.']);
        }
        $token->delete();

        return response()->json(['data' => ['message' => 'Logged out.']]);
    }

    private function issuedToken(NewAccessToken $token, int $status = 200): JsonResponse
    {
        return response()->json(['data' => [
            'user' => new UserResource($token->accessToken->tokenable->refresh()->load(['roles.permissions', 'permissions'])),
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
        ]], $status)->header('Cache-Control', 'no-store');
    }
}
