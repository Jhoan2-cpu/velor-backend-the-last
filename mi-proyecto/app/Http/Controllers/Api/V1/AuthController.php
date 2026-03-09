<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserOauthIdentity;
use App\Models\UserSetting;
use App\Services\Auth\JwtAuthService;
use App\Services\Auth\JwtException;
use App\Services\Auth\SessionRevokedException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function __construct(private readonly JwtAuthService $jwtAuthService)
    {
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'display_name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'locale' => ['required', 'in:es,en'],
            'time_zone_name' => ['required', 'timezone'],
        ]);

        $authData = DB::transaction(function () use ($validated) {
            $user = User::create([
                'display_name' => $validated['display_name'],
                'email' => strtolower($validated['email']),
                'password_hash' => Hash::make($validated['password']),
                'locale' => $validated['locale'],
            ]);

            $settings = $user->settings()->create([
                'locale' => $validated['locale'],
                'time_zone_name' => $validated['time_zone_name'],
            ]);

            if ($user->locale !== $settings->locale) {
                $user->forceFill(['locale' => $settings->locale])->save();
            }

            $tokens = $this->jwtAuthService->issueForNewSession($user);

            return $this->authResponsePayload($user->fresh('settings'), $tokens);
        });

        return response()->json(['data' => $authData], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $user = User::with('settings')
            ->where('email', strtolower($validated['email']))
            ->first();

        if (!$user || !Hash::check($validated['password'], $user->password_hash)) {
            return $this->errorResponse('Invalid credentials.', 'INVALID_CREDENTIALS', 401);
        }

        $settings = $this->ensureSettingsAndSyncLocale($user);
        $tokens = $this->jwtAuthService->issueForNewSession($user);

        return response()->json([
            'data' => $this->authResponsePayload($user->setRelation('settings', $settings), $tokens),
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh_token' => ['required', 'string'],
        ]);

        try {
            $tokens = $this->jwtAuthService->refresh($validated['refresh_token']);
        } catch (SessionRevokedException) {
            return $this->errorResponse('Session revoked.', 'SESSION_REVOKED', 401);
        } catch (JwtException) {
            return $this->errorResponse('Invalid refresh token.', 'TOKEN_INVALID', 401);
        }

        return response()->json([
            'data' => [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'token_type' => $tokens['token_type'],
                'expires_in' => $tokens['expires_in'],
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh_token' => ['nullable', 'string'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $this->jwtAuthService->revokeSession((string) $user->id);

        if (!empty($validated['refresh_token'])) {
            try {
                $this->jwtAuthService->revokeRefreshToken($validated['refresh_token']);
            } catch (JwtException) {
                // Logout remains idempotent even if the provided refresh token is invalid.
            }
        }

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $settings = $this->ensureSettingsAndSyncLocale($user);

        return response()->json([
            'data' => [
                'id' => (string) $user->id,
                'display_name' => $user->display_name,
                'email' => $user->email,
                'locale' => $user->locale,
                'settings' => $this->settingsPayload($settings),
            ],
        ]);
    }

    public function googleRedirect(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'intent' => ['required', 'in:login,register'],
        ]);

        $clientId = (string) config('jwt.google.client_id');
        $redirectUri = (string) config('jwt.google.redirect_uri');

        if ($clientId === '' || $redirectUri === '') {
            return $this->errorResponse('Google OAuth is not configured.', 'GOOGLE_OAUTH_NOT_CONFIGURED', 500);
        }

        $state = (string) Str::uuid();

        Cache::put(
            $this->googleStateKey($state),
            ['intent' => $validated['intent']],
            now()->addSeconds((int) config('jwt.google_oauth_state_ttl', 600))
        );

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'access_type' => 'offline',
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$query);
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');

        if ($state === '' || $code === '' || $request->query('error')) {
            return $this->googleErrorRedirect();
        }

        $storedState = Cache::get($this->googleStateKey($state));
        Cache::forget($this->googleStateKey($state));

        if (!is_array($storedState)) {
            return $this->googleErrorRedirect();
        }

        $clientId = (string) config('jwt.google.client_id');
        $clientSecret = (string) config('jwt.google.client_secret');
        $redirectUri = (string) config('jwt.google.redirect_uri');

        if ($clientId === '' || $clientSecret === '' || $redirectUri === '') {
            return $this->googleErrorRedirect();
        }

        $tokenResponse = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]);

        if ($tokenResponse->failed()) {
            return $this->googleErrorRedirect();
        }

        $tokenData = $tokenResponse->json();
        $googleAccessToken = (string) ($tokenData['access_token'] ?? '');

        if ($googleAccessToken === '') {
            return $this->googleErrorRedirect();
        }

        $profileResponse = Http::withToken($googleAccessToken)
            ->get('https://openidconnect.googleapis.com/v1/userinfo');

        if ($profileResponse->failed()) {
            return $this->googleErrorRedirect();
        }

        $profile = $profileResponse->json();
        $providerUserId = (string) ($profile['sub'] ?? '');
        $email = strtolower((string) ($profile['email'] ?? ''));

        if ($providerUserId === '' || $email === '') {
            return $this->googleErrorRedirect();
        }

        $user = DB::transaction(function () use ($profile, $tokenData, $providerUserId, $email) {
            $identity = UserOauthIdentity::with('user')
                ->where('provider', 'google')
                ->where('provider_user_id', $providerUserId)
                ->first();

            if ($identity) {
                $user = $identity->user;
            } else {
                $user = User::where('email', $email)->first();

                if (!$user) {
                    $locale = $this->normalizeLocale((string) ($profile['locale'] ?? ''));

                    $user = User::create([
                        'display_name' => $this->googleDisplayName($profile, $email),
                        'email' => $email,
                        'password_hash' => Hash::make(Str::random(40)),
                        'locale' => $locale,
                    ]);

                    $user->settings()->create([
                        'locale' => $locale,
                        'time_zone_name' => 'America/Lima',
                    ]);
                }

                $identity = new UserOauthIdentity([
                    'provider' => 'google',
                    'provider_user_id' => $providerUserId,
                ]);
                $identity->user()->associate($user);
            }

            $expiresIn = (int) ($tokenData['expires_in'] ?? 0);
            $identity->fill([
                'provider_email' => $email,
                'avatar_url' => (string) ($profile['picture'] ?? ''),
                'access_token' => (string) ($tokenData['access_token'] ?? ''),
                'refresh_token' => (string) ($tokenData['refresh_token'] ?? ''),
                'token_expires_at' => $expiresIn > 0 ? now()->addSeconds($expiresIn) : null,
            ]);
            $identity->save();

            $this->ensureSettingsAndSyncLocale($user);

            return $user->fresh('settings');
        });

        $tokens = $this->jwtAuthService->issueForNewSession($user);

        $fragment = http_build_query([
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => $tokens['token_type'],
            'expires_in' => $tokens['expires_in'],
        ], '', '&', PHP_QUERY_RFC3986);

        return redirect()->away(rtrim((string) config('jwt.frontend_url'), '/').'/auth/callback#'.$fragment);
    }

    private function authResponsePayload(User $user, array $tokens): array
    {
        $settings = $user->settings ?? $this->ensureSettingsAndSyncLocale($user);

        return [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => $tokens['token_type'],
            'expires_in' => $tokens['expires_in'],
            'user' => $this->userPayload($user),
            'settings' => $this->settingsPayload($settings),
        ];
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => (string) $user->id,
            'display_name' => $user->display_name,
            'email' => $user->email,
            'locale' => $user->locale,
        ];
    }

    private function settingsPayload(UserSetting $settings): array
    {
        return [
            'locale' => $settings->locale,
            'time_zone_name' => $settings->time_zone_name,
        ];
    }

    private function ensureSettingsAndSyncLocale(User $user): UserSetting
    {
        $settings = $user->settings()->firstOrCreate(
            [],
            [
                'locale' => $this->normalizeLocale($user->locale),
                'time_zone_name' => 'America/Lima',
            ]
        );

        if ($user->locale !== $settings->locale) {
            $user->forceFill(['locale' => $settings->locale])->save();
            $user->setAttribute('locale', $settings->locale);
        }

        return $settings;
    }

    private function normalizeLocale(?string $locale): string
    {
        $value = strtolower((string) $locale);

        if (str_starts_with($value, 'es')) {
            return 'es';
        }

        if (str_starts_with($value, 'en')) {
            return 'en';
        }

        return 'es';
    }

    private function googleDisplayName(array $profile, string $email): string
    {
        $name = trim((string) ($profile['name'] ?? ''));

        if ($name !== '') {
            return Str::limit($name, 120, '');
        }

        return Str::limit(strstr($email, '@', true) ?: $email, 120, '');
    }

    private function googleStateKey(string $state): string
    {
        return "auth:google:state:{$state}";
    }

    private function googleErrorRedirect(): RedirectResponse
    {
        return redirect()->away(rtrim((string) config('jwt.frontend_url'), '/').'/login?auth_error=google');
    }

    private function errorResponse(string $message, string $code, int $status): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
