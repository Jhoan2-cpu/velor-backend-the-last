<?php

namespace App\Services\Auth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class JwtService
{
    public function issueAccessToken(string $userId, string $sessionJti): array
    {
        $ttl = (int) config('jwt.access_ttl', 900);
        $token = $this->encode([
            'sub' => $userId,
            'session_jti' => $sessionJti,
            'token_type' => 'access',
        ], $ttl);

        return [
            'token' => $token,
            'ttl' => $ttl,
        ];
    }

    public function issueRefreshToken(string $userId, string $sessionJti): array
    {
        $ttl = (int) config('jwt.refresh_ttl', 2_592_000);
        $token = $this->encode([
            'sub' => $userId,
            'session_jti' => $sessionJti,
            'token_type' => 'refresh',
        ], $ttl);

        $payload = $this->decode($token);

        return [
            'token' => $token,
            'ttl' => $ttl,
            'jti' => (string) $payload['jti'],
            'exp' => (int) $payload['exp'],
        ];
    }

    public function decodeAccessToken(string $token): array
    {
        $payload = $this->decode($token);

        if (($payload['token_type'] ?? null) !== 'access') {
            throw new JwtException('Token type mismatch.');
        }

        return $payload;
    }

    public function decodeRefreshToken(string $token): array
    {
        $payload = $this->decode($token);

        if (($payload['token_type'] ?? null) !== 'refresh') {
            throw new JwtException('Token type mismatch.');
        }

        return $payload;
    }

    public function newSessionJti(): string
    {
        return (string) Str::uuid();
    }

    private function encode(array $claims, int $ttlSeconds): string
    {
        $now = Carbon::now('UTC')->timestamp;

        $payload = array_merge($claims, [
            'iss' => (string) config('jwt.issuer'),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttlSeconds,
            'jti' => (string) Str::uuid(),
        ]);

        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];

        $headerEncoded = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $headerEncoded.'.'.$payloadEncoded, $this->secret(), true);
        $signatureEncoded = $this->base64UrlEncode($signature);

        return $headerEncoded.'.'.$payloadEncoded.'.'.$signatureEncoded;
    }

    private function decode(string $token): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new JwtException('Malformed token.');
        }

        [$headerEncoded, $payloadEncoded, $signatureEncoded] = $parts;

        $header = json_decode($this->base64UrlDecode($headerEncoded), true);
        $payload = json_decode($this->base64UrlDecode($payloadEncoded), true);

        if (!is_array($header) || !is_array($payload)) {
            throw new JwtException('Invalid token payload.');
        }

        if (($header['alg'] ?? null) !== 'HS256') {
            throw new JwtException('Unsupported token algorithm.');
        }

        $expectedSignature = $this->base64UrlEncode(
            hash_hmac('sha256', $headerEncoded.'.'.$payloadEncoded, $this->secret(), true)
        );

        if (!hash_equals($expectedSignature, $signatureEncoded)) {
            throw new JwtException('Invalid token signature.');
        }

        $now = Carbon::now('UTC')->timestamp;
        $nbf = (int) ($payload['nbf'] ?? 0);
        $exp = (int) ($payload['exp'] ?? 0);

        if ($nbf > $now || $exp <= $now) {
            throw new JwtException('Token expired or not yet valid.');
        }

        if (($payload['iss'] ?? null) !== (string) config('jwt.issuer')) {
            throw new JwtException('Invalid token issuer.');
        }

        if (empty($payload['sub']) || empty($payload['session_jti']) || empty($payload['jti'])) {
            throw new JwtException('Missing token claims.');
        }

        return $payload;
    }

    private function secret(): string
    {
        $secret = (string) config('jwt.secret', '');

        if (str_starts_with($secret, 'base64:')) {
            $decoded = base64_decode(substr($secret, 7), true);

            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        if ($secret === '') {
            throw new JwtException('JWT secret is not configured.');
        }

        return $secret;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $padding = strlen($value) % 4;

        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        if ($decoded === false) {
            throw new JwtException('Invalid base64 value.');
        }

        return $decoded;
    }
}
