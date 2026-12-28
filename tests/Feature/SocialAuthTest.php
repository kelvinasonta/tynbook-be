<?php

namespace Tests\Feature;

use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class SocialAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.auth_social' => true]);
    }

    public function test_providers_endpoint_reflects_oauth_configuration(): void
    {
        config([
            'services.google.client_id' => 'google-id',
            'services.google.client_secret' => 'google-secret',
            'services.github.client_id' => null,
            'services.github.client_secret' => null,
        ]);

        $this->getJson('/api/auth/oauth/providers')
            ->assertOk()
            ->assertJson([
                'providers' => [
                    'google' => true,
                    'github' => false,
                ],
            ]);
    }

    public function test_unconfigured_provider_redirects_gracefully_with_error(): void
    {
        config([
            'services.github.client_id' => null,
            'services.github.client_secret' => null,
        ]);

        $response = $this->get('/api/auth/oauth/github/redirect?mode=register');

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('/auth?', $location);
        $this->assertStringContainsString('mode=register', $location);
        $this->assertStringContainsString('oauth_error=', $location);
    }

    public function test_redirect_generates_single_use_state_for_configured_provider(): void
    {
        config([
            'services.google.client_id' => 'google-id',
            'services.google.client_secret' => 'google-secret',
            'services.google.redirect' => 'http://localhost:5173/api/auth/oauth/google/callback',
        ]);

        $providerMock = Mockery::mock();
        $providerMock->shouldReceive('stateless')->once()->andReturnSelf();
        $providerMock->shouldReceive('with')->once()->withArgs(function (array $params) {
            return isset($params['state']) && is_string($params['state']) && strlen($params['state']) >= 32;
        })->andReturnSelf();
        $providerMock->shouldReceive('redirect')->once()->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth'));

        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($providerMock);

        $this->get('/api/auth/oauth/google/redirect?mode=login')
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth');
    }

    public function test_callback_creates_new_user_and_workspace_and_exchanges_one_time_code(): void
    {
        config([
            'services.google.client_id' => 'google-id',
            'services.google.client_secret' => 'google-secret',
        ]);

        $state = 'valid-state-nonce-123456';
        Cache::put("oauth_state:{$state}", [
            'provider' => 'google',
            'mode' => 'register',
        ], now()->addMinutes(10));

        $socialiteUser = (new SocialiteUser())->map([
            'id' => 'google-uid-9988',
            'name' => 'Kemi Adesanya',
            'email' => 'kemi@adesanyaholdings.ng',
            'avatar' => 'https://example.com/avatar.png',
        ])->setRaw([
            'sub' => 'google-uid-9988',
            'email_verified' => true,
        ]);

        $providerMock = Mockery::mock();
        $providerMock->shouldReceive('stateless')->once()->andReturnSelf();
        $providerMock->shouldReceive('user')->once()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($providerMock);

        $callbackResponse = $this->get("/api/auth/oauth/google/callback?state={$state}&code=google-auth-code");

        $callbackResponse->assertRedirect();
        $location = (string) $callbackResponse->headers->get('Location');
        $this->assertStringContainsString('/auth/callback?code=', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $exchangeCode = $query['code'] ?? '';
        $this->assertNotEmpty($exchangeCode);

        $exchange = $this->postJson('/api/auth/oauth/exchange', [
            'code' => $exchangeCode,
        ])->assertOk();

        $exchange->assertJsonPath('is_new_user', true);
        $exchange->assertJsonPath('user.email', 'kemi@adesanyaholdings.ng');
        $exchange->assertJsonPath('user.oauth_provider', 'google');
        $exchange->assertJsonPath('role', 'owner');
        $this->assertNotEmpty($exchange->json('token'));
        $this->assertSame('NGN', $exchange->json('business.currency'));

        // Exchange code is single-use
        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $exchangeCode,
        ])->assertStatus(422);

        // OAuth-only user attempting password login receives 401 InvalidCredentials
        $this->postJson('/api/auth/login', [
            'email' => 'kemi@adesanyaholdings.ng',
            'password' => 'anything123',
        ])->assertStatus(401);
    }

    public function test_callback_links_existing_email_user_and_rejects_expired_state(): void
    {
        config([
            'services.github.client_id' => 'gh-id',
            'services.github.client_secret' => 'gh-secret',
        ]);

        // Missing or invalid state rejects cleanly via redirect
        $invalid = $this->get('/api/auth/oauth/github/callback?state=expired&code=abc');
        $invalid->assertRedirect();
        $this->assertStringContainsString('oauth_error=', (string) $invalid->headers->get('Location'));

        $existing = User::factory()->create([
            'name' => 'Ibrahim Musa',
            'email' => 'ibrahim@northgate.ng',
        ]);

        $state = 'github-state-xyz-789';
        Cache::put("oauth_state:{$state}", [
            'provider' => 'github',
            'mode' => 'login',
        ], now()->addMinutes(10));

        $socialiteUser = (new SocialiteUser())->map([
            'id' => 'gh-554433',
            'name' => 'Ibrahim Musa',
            'email' => 'ibrahim@northgate.ng',
        ]);

        $providerMock = Mockery::mock();
        $providerMock->shouldReceive('stateless')->once()->andReturnSelf();
        $providerMock->shouldReceive('user')->once()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->once()->with('github')->andReturn($providerMock);

        $callback = $this->get("/api/auth/oauth/github/callback?state={$state}&code=gh-code");
        $callback->assertRedirect();
        parse_str((string) parse_url((string) $callback->headers->get('Location'), PHP_URL_QUERY), $query);

        $exchange = $this->postJson('/api/auth/oauth/exchange', [
            'code' => $query['code'],
        ])->assertOk();

        $exchange->assertJsonPath('is_new_user', false);
        $exchange->assertJsonPath('user.id', $existing->uuid);
        $exchange->assertJsonPath('user.oauth_provider', 'github');
    }

    public function test_mobile_app_redirect_returns_exchange_code_to_custom_scheme(): void
    {
        config()->set([
            'app.frontend_url' => 'http://localhost:5173',
            'services.google.client_id' => 'google-client-id',
            'services.google.client_secret' => 'google-secret',
            'services.google.redirect' => 'http://localhost:8000/api/auth/oauth/google/callback',
        ]);

        // Unconfigured/malicious external redirect must fall back safely
        $unsafe = $this->get('/api/auth/oauth/unsupported/redirect?app_redirect=https://evil.example/steal');
        $unsafe->assertRedirect();
        $this->assertStringStartsWith('http://localhost:5173/auth', (string) $unsafe->headers->get('Location'));

        $existing = User::factory()->create([
            'name' => 'Mobile Founder',
            'email' => 'founder@tynbook.ng',
        ]);

        $state = 'mobile-state-123';
        Cache::put("oauth_state:{$state}", [
            'provider' => 'google',
            'mode' => 'login',
            'app_redirect' => 'tynbook://auth-callback',
        ], now()->addMinutes(10));

        $socialiteUser = (new SocialiteUser())->map([
            'id' => 'google-mob-99',
            'name' => 'Mobile Founder',
            'email' => 'founder@tynbook.ng',
        ]);

        $providerMock = Mockery::mock();
        $providerMock->shouldReceive('stateless')->once()->andReturnSelf();
        $providerMock->shouldReceive('user')->once()->andReturn($socialiteUser);
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($providerMock);

        $callback = $this->get("/api/auth/oauth/google/callback?state={$state}&code=mob-code");
        $callback->assertRedirect();

        $location = (string) $callback->headers->get('Location');
        $this->assertStringStartsWith('tynbook://auth-callback?code=', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $exchange = $this->postJson('/api/auth/oauth/exchange', [
            'code' => $query['code'],
        ])->assertOk();

        $exchange->assertJsonPath('user.id', $existing->uuid);
        $exchange->assertJsonPath('user.oauth_provider', 'google');
    }
}
