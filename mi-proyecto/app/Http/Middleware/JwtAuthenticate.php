<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\JwtAuthService;
use App\Services\Auth\JwtException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class JwtAuthenticate
{
    public function __construct(private readonly JwtAuthService $jwtAuthService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (!$token) {
            return $this->unauthorized('Unauthenticated.', 'TOKEN_INVALID');
        }

        try {
            $payload = $this->jwtAuthService->decodeAccessToken($token);
            $userId = (string) $payload['sub'];
            $sessionJti = (string) $payload['session_jti'];

            if (!$this->jwtAuthService->isCurrentSessionJti($userId, $sessionJti)) {
                return $this->unauthorized('Session revoked.', 'SESSION_REVOKED');
            }

            $user = User::with('settings')->find($userId);

            if (!$user) {
                return $this->unauthorized('Unauthenticated.', 'TOKEN_INVALID');
            }

            Auth::setUser($user);
            $request->setUserResolver(static fn (): User => $user);
            $request->attributes->set('jwt_payload', $payload);
        } catch (JwtException) {
            return $this->unauthorized('Invalid token.', 'TOKEN_INVALID');
        }

        return $next($request);
    }

    private function unauthorized(string $message, string $code): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'code' => $code,
        ], 401);
    }
}
