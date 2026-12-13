<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Modules\Auth\Models\User;
use Tests\TestCase;

class AuthSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_oauth_rejects_unverified_google_email_and_does_not_link_unverified_existing_user(): void
    {
        config([
            'features.auth_social' => true,
            'services.google.client_id' => 'google-id',
            'services.google.client_secret' => 'google-secret',
            'services.google.redirect' => 'http://localhost:8000/api/auth/oauth/google/callback',
        ]);

        // 1. Google payload with email_verified = false is rejected
        $state1 = 'state-unverified-google';
        Cache::put("oauth_state:{$state1}", ['provider' => 'google', 'mode' => 'login'], now()->addMinutes(10));

        $unverifiedGoogle = (new SocialiteUser())->map([
            'id' => 'g-1',
            'name' => 'Attacker',
            'email' => 'victim@collectng.ng',
        ])->setRaw(['sub' => 'g-1', 'email_verified' => false]);

        $mock1 = Mockery::mock();
        $mock1->shouldReceive('stateless')->once()->andReturnSelf();
        $mock1->shouldReceive('user')->once()->andReturn($unverifiedGoogle);
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($mock1);

        $res1 = $this->get("/api/auth/oauth/google/callback?state={$state1}&code=c1");
        $res1->assertRedirect();
        $this->assertStringContainsString('oauth_error=', (string) $res1->headers->get('Location'));

        // 2. Verified Google payload cannot auto-link to an existing UNVERIFIED password account
        $unverifiedLocal = User::factory()->unverified()->create([
            'email' => 'victim@collectng.ng',
            'oauth_provider' => null,
            'oauth_provider_id' => null,
        ]);

        $state2 = 'state-pre-takeover';
        Cache::put("oauth_state:{$state2}", ['provider' => 'google', 'mode' => 'login'], now()->addMinutes(10));

        $verifiedGoogle = (new SocialiteUser())->map([
            'id' => 'g-2',
            'name' => 'Victim',
            'email' => 'victim@collectng.ng',
        ])->setRaw(['sub' => 'g-2', 'email_verified' => true]);

        $mock2 = Mockery::mock();
        $mock2->shouldReceive('stateless')->once()->andReturnSelf();
        $mock2->shouldReceive('user')->once()->andReturn($verifiedGoogle);
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($mock2);

        $res2 = $this->get("/api/auth/oauth/google/callback?state={$state2}&code=c2");
        $res2->assertRedirect();
        $this->assertStringContainsString('oauth_error=', (string) $res2->headers->get('Location'));

        $unverifiedLocal->refresh();
        $this->assertNull($unverifiedLocal->email_verified_at);
        $this->assertNull($unverifiedLocal->oauth_provider);
    }

    public function test_oauth_does_not_mutate_suspended_user(): void
    {
        config([
            'features.auth_social' => true,
            'services.google.client_id' => 'google-id',
            'services.google.client_secret' => 'google-secret',
            'services.google.redirect' => 'http://localhost:8000/api/auth/oauth/google/callback',
        ]);

        $suspended = User::factory()->create([
            'email' => 'suspended@collectng.ng',
            'is_suspended' => true,
            'oauth_provider' => null,
            'last_login_at' => null,
        ]);

        $state = 'state-suspended';
        Cache::put("oauth_state:{$state}", ['provider' => 'google', 'mode' => 'login'], now()->addMinutes(10));

        $socialUser = (new SocialiteUser())->map([
            'id' => 'g-susp',
            'name' => 'Suspended',
            'email' => 'suspended@collectng.ng',
        ])->setRaw(['sub' => 'g-susp', 'email_verified' => true]);

        $mock = Mockery::mock();
        $mock->shouldReceive('stateless')->once()->andReturnSelf();
        $mock->shouldReceive('user')->once()->andReturn($socialUser);
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($mock);

        $res = $this->get("/api/auth/oauth/google/callback?state={$state}&code=cs");
        $res->assertRedirect();
        $this->assertStringContainsString('suspended', strtolower((string) $res->headers->get('Location')));

        $suspended->refresh();
        $this->assertNull($suspended->oauth_provider);
        $this->assertNull($suspended->last_login_at);
    }

    public function test_temp_verify_token_is_hidden_from_sessions_and_blocked_on_protected_routes(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $tempToken = $user->createToken('verify-email-token | 127.0.0.1', ['verify-email'], now()->addMinutes(30))->plainTextToken;
        $fullToken = $user->createToken('spa-token | 127.0.0.1', ['*'])->plainTextToken;

        // Temp token cannot access /api/auth/me even though user is verified
        $this->withToken($tempToken)->getJson('/api/auth/me')->assertStatus(403);

        $this->app['auth']->forgetGuards();

        // Full token can list sessions, and temp token is excluded
        $sessions = $this->withToken($fullToken)->getJson('/api/auth/sessions')->assertOk()->json('sessions');
        $this->assertCount(1, $sessions);
        $this->assertStringNotContainsString('verify-email-token', $sessions[0]['name']);
    }

    public function test_password_reset_burns_token_after_max_invalid_attempts(): void
    {
        $user = User::factory()->create(['email' => 'lockout@collectng.ng']);
        $plain = Str::random(64);

        DB::table('password_reset_tokens')->insert([
            'email' => 'lockout@collectng.ng',
            'token' => Hash::make($plain),
            'created_at' => now(),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/reset-password', [
                'email' => 'lockout@collectng.ng',
                'token' => str_repeat('a', 64),
                'password' => 'newsecret123',
                'password_confirmation' => 'newsecret123',
            ])->assertStatus(422);
        }

        // Token record must now be deleted (burned)
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'lockout@collectng.ng']);
    }

    public function test_update_password_revokes_other_sessions_by_default(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email_verified_at' => now(),
            'password' => Hash::make('oldsecret123'),
        ]);

        $otherToken = $user->createToken('other-device');
        $currentToken = $user->createToken('current-device');

        $this->withToken($currentToken->plainTextToken)->putJson('/api/auth/password', [
            'current_password' => 'oldsecret123',
            'password' => 'newsecret123',
            'password_confirmation' => 'newsecret123',
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
    }

    public function test_auth_responses_use_strict_resources_and_prevent_email_enumeration(): void
    {
        $user = User::factory()->create([
            'email' => 'verified@collectng.ng',
            'email_verified_at' => now(),
            'is_super_admin' => false,
            'is_suspended' => false,
        ]);

        $business = \Modules\Workspace\Models\Business::create([
            'owner_id' => $user->id,
            'name' => 'Verified Biz',
            'email' => 'verified@collectng.ng',
            'currency' => 'NGN',
        ]);
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        $me = $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->assertOk();
        $meUser = $me->json('user');
        $this->assertArrayNotHasKey('active_business_id', $meUser);
        $this->assertArrayNotHasKey('is_suspended', $meUser);
        $this->assertArrayNotHasKey('is_super_admin', $meUser);
        $this->assertArrayNotHasKey('deleted_at', $meUser);
        $this->assertArrayNotHasKey('owner_id', $me->json('business'));
        $this->assertArrayNotHasKey('owner_id', $me->json('organizations.0'));
        $this->assertArrayNotHasKey('pivot', $me->json('organizations.0'));

        $r1 = $this->postJson('/api/auth/email/verify', [
            'email' => 'nonexistent@collectng.ng',
            'code' => '123456',
        ])->assertStatus(422);

        $r2 = $this->postJson('/api/auth/email/verify', [
            'email' => 'verified@collectng.ng',
            'code' => '123456',
        ])->assertStatus(422);

        $this->assertSame($r1->json('errors.email.0'), $r2->json('errors.email.0'));
    }
}
