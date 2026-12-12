<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class ApiAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_party_frontend_can_login_and_receive_passport_tokens(): void
    {
        $client = $this->firstPartyPasswordClient();
        $user = User::factory()->create();

        $response = $this->withHeader('Origin', 'http://localhost:3000')->postJson('/api/auth/login', [
            'login' => $user->username,
            'password' => 'password',
            'client_id' => (string) $client->id,
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure([
                'authorization' => [
                    'token_type',
                    'expires_in',
                    'access_token',
                    'refresh_token',
                ],
            ]);

        $this->assertDatabaseHas('login_attempts', [
            'user_id' => $user->id,
            'provider' => 'password',
            'is_success' => true,
        ]);
        $this->assertDatabaseHas('user_security_logs', [
            'user_id' => $user->id,
            'event' => 'login_success',
        ]);
    }

    public function test_login_rejects_an_origin_not_allowed_for_the_frontend_client(): void
    {
        $client = $this->firstPartyPasswordClient();
        $user = User::factory()->create();

        $this->withHeader('Origin', 'https://untrusted.example')->postJson('/api/auth/login', [
            'login' => $user->username,
            'password' => 'password',
            'client_id' => (string) $client->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('client_id');
    }

    public function test_locked_user_cannot_login_from_a_first_party_frontend(): void
    {
        $client = $this->firstPartyPasswordClient();
        $user = User::factory()->create([
            'status' => User::STATUS_LOCKED,
            'locked_reason' => 'Vi phạm quy định',
        ]);

        $this->withHeader('Origin', 'http://localhost:3000')->postJson('/api/auth/login', [
            'login' => $user->username,
            'password' => 'password',
            'client_id' => (string) $client->id,
        ])->assertStatus(423)
            ->assertJsonPath('success', false)
            ->assertJsonPath('locked_reason', 'Vi phạm quy định');

        $this->assertDatabaseHas('login_attempts', [
            'user_id' => $user->id,
            'is_success' => false,
            'failure_reason' => 'user_locked',
        ]);
    }

    public function test_reused_refresh_token_has_machine_readable_session_rejection(): void
    {
        $client = $this->firstPartyPasswordClient();
        $user = User::factory()->create();
        $login = $this->withHeader('Origin', 'http://localhost:3000')->postJson('/api/auth/login', [
            'login' => $user->username, 'password' => 'password', 'client_id' => (string) $client->id,
        ])->assertOk();
        $payload = ['client_id' => (string) $client->id, 'refresh_token' => $login->json('authorization.refresh_token')];
        $this->postJson('/api/auth/refresh', $payload)->assertOk();
        $this->postJson('/api/auth/refresh', $payload)->assertStatus(422)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_browser_session_rotates_an_http_only_cookie_and_logs_out_without_a_bearer(): void
    {
        $client = $this->firstPartyPasswordClient();
        $user = User::factory()->create();
        $origin = 'http://localhost:3000';
        $session = ['client_id' => (string) $client->id];
        config()->set('cors.static_allowed_origins', [$origin]);
        $this->withHeader('Origin', $origin)->withServerVariables(['HTTPS' => 'on']);

        $this->postJson('/api/auth/browser/refresh', $session)->assertUnauthorized();
        $login = $this->postJson('/api/auth/browser/login', [
            ...$session,
            'login' => $user->username,
            'password' => 'password',
        ])->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', $origin)
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertJsonMissingPath('authorization.refresh_token');

        $cookie = $login->headers->getCookies()[0];
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isPartitioned());
        $this->assertSame('none', $cookie->getSameSite());
        $this->assertSame('/api/auth/browser', $cookie->getPath());
        $this->assertSame('', $cookie->getDomain() ?? '');
        $this->assertStringContainsString('no-store', $login->headers->get('Cache-Control'));

        $refresh = $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->postJson('/api/auth/browser/refresh', $session)
            ->assertOk()->assertJsonMissingPath('refresh_token');
        $rotated = $refresh->getCookie($cookie->getName(), decrypt: false);
        $this->assertNotSame($cookie->getValue(), $rotated->getValue());
        $this->postJson('/api/auth/browser/refresh', $session)->assertStatus(422)
            ->assertJsonPath('error', 'invalid_grant')->assertCookieMissing($cookie->getName());

        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$refresh->json('access_token')])
            ->assertOk()->assertJsonPath('user.id', $user->id);

        $this->withUnencryptedCookie($rotated->getName(), $rotated->getValue())
            ->postJson('/api/auth/browser/logout', $session)->assertOk()->assertCookieExpired($cookie->getName());
        $this->assertTrue($user->tokens()->where('revoked', false)->doesntExist());
        $this->postJson('/api/auth/browser/refresh', $session)->assertStatus(422)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_browser_cookie_endpoints_require_a_registered_origin_and_json(): void
    {
        $client = $this->firstPartyPasswordClient();
        $session = ['client_id' => (string) $client->id];

        $this->withHeader('Origin', 'https://untrusted.example')
            ->postJson('/api/auth/browser/logout', $session)
            ->assertUnprocessable()->assertJsonValidationErrors('client_id');

        $this->withHeader('Origin', 'http://localhost:3000')
            ->post('/api/auth/browser/logout', $session, ['Accept' => 'application/json'])
            ->assertUnsupportedMediaType();
    }

    private function firstPartyPasswordClient(): Client
    {
        $client = app(ClientRepository::class)->createPasswordGrantClient(
            'Frontend test client',
            confidential: true,
        );

        $client->forceFill([
            'is_first_party' => true,
            'allows_direct_login' => true,
            'allowed_origins' => ['http://localhost:3000'],
        ])->save();

        config()->set('sso.password_client_id', (string) $client->id);
        config()->set('sso.password_client_secret', $client->plain_secret);

        return $client;
    }
}
