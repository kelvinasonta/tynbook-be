<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Models\LoginAttempt;
use Modules\Auth\Models\User;
use Modules\Auth\Services\TwoFactorService;
use Modules\Notifications\Mail\NewDeviceLoginMail;
use Modules\Workspace\Models\Business;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_enforces_password_strength(): void
    {
        $this->postJson('/api/auth/reset-password', [
            'email' => 'weak@tynbook.ng',
            'token' => str_repeat('a', 32),
            'password' => 'abc',
            'password_confirmation' => 'abc',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_two_factor_lifecycle_and_login_challenge(): void
    {
        $user = User::factory()->create([
            'email' => '2fa@tynbook.ng',
            'password' => Hash::make('Secret1234'),
            'email_verified_at' => now(),
        ]);

        $token = $user->createToken('test-session')->plainTextToken;

        // 1. Provision 2FA
        $setup = $this->withToken($token)->postJson('/api/auth/2fa/setup', [
            'current_password' => 'Secret1234',
        ])->assertOk();

        $secret = (string) $setup->json('secret');
        $recoveryCodes = $setup->json('recovery_codes');
        $this->assertNotEmpty($secret);
        $this->assertCount(8, $recoveryCodes);
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());

        // 2. Confirm with valid TOTP code
        $totpCode = $this->generateTotp($secret);
        $this->withToken($token)->postJson('/api/auth/2fa/confirm', [
            'code' => $totpCode,
        ])->assertOk();

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        // 3. Login requires 2FA challenge
        $login = $this->postJson('/api/auth/login', [
            'email' => '2fa@tynbook.ng',
            'password' => 'Secret1234',
        ])->assertStatus(403);

        $this->assertSame('TWO_FACTOR_REQUIRED', $login->json('code'));
        $challengeToken = (string) $login->json('two_factor_token');
        $this->assertNotEmpty($challengeToken);

        // 4. Complete challenge using a single-use recovery code
        $recovery = (string) $recoveryCodes[0];
        $this->postJson('/api/auth/2fa/challenge', [
            'two_factor_token' => $challengeToken,
            'code' => $recovery,
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'user']);

        // Same recovery code cannot be reused
        $this->assertFalse(app(TwoFactorService::class)->verifyChallenge($user->fresh(), $recovery));

        // 5. Disable 2FA
        $this->withToken($token)->deleteJson('/api/auth/2fa', [
            'current_password' => 'Secret1234',
        ])->assertOk();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_revoke_all_other_sessions_preserves_current_token(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $current = $user->createToken('current-device')->plainTextToken;
        $user->createToken('other-device-1');
        $user->createToken('other-device-2');

        $this->assertSame(3, $user->tokens()->count());

        $this->withToken($current)
            ->deleteJson('/api/auth/sessions')
            ->assertOk()
            ->assertJsonPath('revoked_count', 2);

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_new_device_login_queues_alert_email(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'device@tynbook.ng',
            'password' => Hash::make('Secret1234'),
            'email_verified_at' => now(),
        ]);

        LoginAttempt::create([
            'user_id' => $user->id,
            'email' => 'device@tynbook.ng',
            'successful' => true,
            'ip_address' => '10.0.0.1',
            'device_label' => 'Safari on iOS',
            'created_at' => now()->subDay(),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Macintosh) Chrome/120.0'])
            ->postJson('/api/auth/login', [
                'email' => 'device@tynbook.ng',
                'password' => 'Secret1234',
            ])
            ->assertOk();

        Mail::assertQueued(NewDeviceLoginMail::class);
    }

    public function test_oauth_unlink_and_account_deletion_rules(): void
    {
        $user = User::factory()->create([
            'email' => 'oauth@tynbook.ng',
            'password' => null,
            'oauth_provider' => 'google',
            'oauth_provider_id' => 'google-123',
            'email_verified_at' => now(),
        ]);

        $token = $user->createToken('test-session')->plainTextToken;

        $this->assertFalse((new \Modules\Auth\Http\Resources\UserResource($user))->resolve()['has_password']);

        // Cannot unlink without password
        $this->withToken($token)->deleteJson('/api/auth/oauth')->assertStatus(422);

        // Set password, then unlink succeeds
        $user->forceFill(['password' => Hash::make('Secret1234')])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->deleteJson('/api/auth/oauth')->assertOk();
        $this->assertNull($user->fresh()->oauth_provider);

        // Cannot delete account while owning a business
        $business = Business::create([
            'name' => 'Owned Co',
            'slug' => 'owned-co',
            'owner_id' => $user->id,
        ]);

        $this->withToken($token)->deleteJson('/api/auth/account', [
            'current_password' => 'Secret1234',
        ])->assertStatus(422);

        // Once no owned businesses remain, account soft-deletes and tokens are revoked
        $business->forceDelete();

        $this->withToken($token)->deleteJson('/api/auth/account', [
            'current_password' => 'Secret1234',
        ])->assertOk();

        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertSame(0, $user->tokens()->count());

        // Anonymize PII once retention window passes
        $user->forceFill(['deleted_at' => now()->subDays(31)])->save();
        $this->artisan('tynbook:purge-deleted-accounts', ['--days' => 30])->assertExitCode(0);

        $purged = User::withTrashed()->findOrFail($user->id);
        $this->assertSame('Deleted User', $purged->name);
        $this->assertStringEndsWith('@deleted.local', $purged->email);
        $this->assertNull($purged->password);
    }

    private function generateTotp(string $base32Secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $clean = strtoupper($base32Secret);
        $bits = '';
        for ($i = 0; $i < strlen($clean); $i++) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $clean[$i])), 5, '0', STR_PAD_LEFT);
        }
        $binaryKey = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $binaryKey .= chr((int) bindec($byte));
            }
        }

        $counter = (int) floor(time() / 30);
        $binCounter = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $binCounter, $binaryKey, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($truncated % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
