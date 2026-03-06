<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class JwtAuthService
{
    public function __construct(private readonly JwtService $jwtService)
    {
    }

    public function issueForNewSession(User $user): array
    {
        $sessionJti = $this->jwtService->newSessionJti();

        return $this->issueForExistingSession($user, $sessionJti);
    }

    public function issueForExistingSession(User $user, string $sessionJti): array
    {
        $userId = (string) $user->getKey();
        $access = $this->jwtService->issueAccessToken($userId, $sessionJti);
        $refresh = $this->jwtService->issueRefreshToken($userId, $sessionJti);

        $this->storeCurrentSessionJti($userId, $sessionJti);
        $this->storeRefreshToken(
            refreshJti: (string) $refresh['jti'],
            userId: $userId,
            sessionJti: $sessionJti,
            expiresAt: (int) $refresh['exp'],
        );

        return [
            'access_token' => (string) $access['token'],
            'refresh_token' => (string) $refresh['token'],
            'token_type' => 'Bearer',
            'expires_in' => (int) $access['ttl'],
            'session_jti' => $sessionJti,
        ];
    }

    public function refresh(string $refreshToken): array
    {
        $payload = $this->jwtService->decodeRefreshToken($refreshToken);
        $userId = (string) $payload['sub'];
        $sessionJti = (string) $payload['session_jti'];
        $refreshJti = (string) $payload['jti'];

        if (!$this->isCurrentSessionJti($userId, $sessionJti)) {
            throw new SessionRevokedException('Session was revoked.');
        }

        $storedToken = Cache::get($this->refreshTokenKey($refreshJti));

        if (!is_array($storedToken)) {
            throw new JwtException('Refresh token was revoked.');
        }

        if (
            (string) ($storedToken['user_id'] ?? '') !== $userId
            || (string) ($storedToken['session_jti'] ?? '') !== $sessionJti
        ) {
            throw new JwtException('Refresh token does not match session.');
        }

        Cache::forget($this->refreshTokenKey($refreshJti));

        $user = User::with('settings')->find($userId);

        if (!$user) {
            throw new JwtException('User was not found.');
        }

        return $this->issueForExistingSession($user, $sessionJti);
    }

    public function decodeAccessToken(string $accessToken): array
    {
        return $this->jwtService->decodeAccessToken($accessToken);
    }

    public function isCurrentSessionJti(string $userId, string $sessionJti): bool
    {
        $current = Cache::get($this->sessionKey($userId));

        return is_string($current) && hash_equals($current, $sessionJti);
    }

    public function revokeSession(string $userId): void
    {
        Cache::forget($this->sessionKey($userId));
    }

    public function revokeRefreshToken(string $refreshToken): void
    {
        $payload = $this->jwtService->decodeRefreshToken($refreshToken);
        $refreshJti = (string) $payload['jti'];

        Cache::forget($this->refreshTokenKey($refreshJti));
    }

    private function storeCurrentSessionJti(string $userId, string $sessionJti): void
    {
        Cache::put(
            $this->sessionKey($userId),
            $sessionJti,
            now()->addSeconds((int) config('jwt.refresh_ttl', 2_592_000))
        );
    }

    private function storeRefreshToken(string $refreshJti, string $userId, string $sessionJti, int $expiresAt): void
    {
        Cache::put(
            $this->refreshTokenKey($refreshJti),
            [
                'user_id' => $userId,
                'session_jti' => $sessionJti,
            ],
            Carbon::createFromTimestampUTC($expiresAt)
        );
    }

    private function sessionKey(string $userId): string
    {
        return "auth:user:{$userId}:current_session_jti";
    }

    private function refreshTokenKey(string $refreshJti): string
    {
        return "auth:refresh:{$refreshJti}";
    }
}
