<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_user_and_settings_and_returns_tokens(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'display_name' => 'Anton Rivera',
            'email' => 'anton@velor.app',
            'password' => 'secret12345',
            'password_confirmation' => 'secret12345',
            'locale' => 'es',
            'time_zone_name' => 'America/Lima',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.id', fn (string $value): bool => $value !== '')
            ->assertJsonPath('data.user.display_name', 'Anton Rivera')
            ->assertJsonPath('data.user.email', 'anton@velor.app')
            ->assertJsonPath('data.user.locale', 'es')
            ->assertJsonPath('data.settings.locale', 'es')
            ->assertJsonPath('data.settings.time_zone_name', 'America/Lima');

        $user = User::where('email', 'anton@velor.app')->firstOrFail();

        $this->assertTrue(Hash::check('secret12345', $user->password_hash));
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'display_name' => 'Anton Rivera',
            'locale' => 'es',
        ]);
        $this->assertDatabaseHas('user_settings', [
            'user_id' => $user->id,
            'locale' => 'es',
            'time_zone_name' => 'America/Lima',
        ]);
    }

    public function test_login_invalidates_previous_session_for_same_user(): void
    {
        $user = $this->seedUser();

        $loginOne = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        $accessOne = (string) $loginOne->json('data.access_token');

        $loginTwo = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        $accessTwo = (string) $loginTwo->json('data.access_token');

        $this->withToken($accessOne)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SESSION_REVOKED');

        $this->withToken($accessTwo)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', (string) $user->id);
    }

    public function test_refresh_rotates_refresh_token(): void
    {
        $user = $this->seedUser();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        $refreshOne = (string) $login->json('data.refresh_token');

        $refreshResponse = $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $refreshOne,
        ])->assertOk();

        $refreshTwo = (string) $refreshResponse->json('data.refresh_token');

        $this->assertNotSame($refreshOne, $refreshTwo);

        $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $refreshOne,
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'TOKEN_INVALID');
    }

    public function test_logout_revokes_active_session(): void
    {
        $user = $this->seedUser();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        $accessToken = (string) $login->json('data.access_token');
        $refreshToken = (string) $login->json('data.refresh_token');

        $this->withToken($accessToken)
            ->postJson('/api/v1/auth/logout', [
                'refresh_token' => $refreshToken,
            ])->assertOk()
            ->assertJsonPath('message', 'Logged out.');

        $this->withToken($accessToken)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SESSION_REVOKED');
    }

    public function test_me_returns_string_id_and_settings(): void
    {
        $register = $this->postJson('/api/v1/auth/register', [
            'display_name' => 'Ana Torres',
            'email' => 'ana@velor.app',
            'password' => 'secret12345',
            'password_confirmation' => 'secret12345',
            'locale' => 'en',
            'time_zone_name' => 'America/New_York',
        ])->assertCreated();

        $accessToken = (string) $register->json('data.access_token');

        $this->withToken($accessToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', fn (string $value): bool => $value !== '')
            ->assertJsonPath('data.display_name', 'Ana Torres')
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.settings.locale', 'en')
            ->assertJsonPath('data.settings.time_zone_name', 'America/New_York');
    }

    public function test_login_with_invalid_credentials_returns_invalid_credentials_code(): void
    {
        $this->seedUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'anton@velor.app',
            'password' => 'wrong-password',
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
    }

    public function test_refresh_from_revoked_session_returns_session_revoked_code(): void
    {
        $user = $this->seedUser();

        $loginOne = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        $oldRefreshToken = (string) $loginOne->json('data.refresh_token');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $oldRefreshToken,
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'SESSION_REVOKED');
    }

    public function test_validation_error_format_for_register(): void
    {
        $this->postJson('/api/v1/auth/register', [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The given data was invalid.')
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure([
                'message',
                'code',
                'errors' => [
                    'display_name',
                    'email',
                    'password',
                    'locale',
                    'time_zone_name',
                ],
            ]);
    }

    public function test_google_redirect_returns_config_error_when_not_configured(): void
    {
        config()->set('jwt.google.client_id', '');
        config()->set('jwt.google.redirect_uri', '');

        $this->getJson('/api/v1/auth/google/redirect?intent=login')
            ->assertStatus(500)
            ->assertJsonPath('code', 'GOOGLE_OAUTH_NOT_CONFIGURED');
    }

    private function seedUser(): User
    {
        $user = User::create([
            'display_name' => 'Anton Rivera',
            'email' => 'anton@velor.app',
            'password_hash' => Hash::make('secret12345'),
            'locale' => 'es',
        ]);

        $user->settings()->create([
            'locale' => 'es',
            'time_zone_name' => 'America/Lima',
        ]);

        return $user;
    }
}
