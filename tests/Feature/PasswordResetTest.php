<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Notifications\Mail\PasswordChangedMail;
use Modules\Notifications\Mail\PasswordResetMail;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_and_reset_password_flow_updates_password_and_revokes_tokens(): void
    {
        Mail::fake();

        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Amina Yusuf',
            'email' => 'amina@reset.ng',
            'password' => 'oldsecret123',
            'business_name' => 'Amina Foods Ltd',
        ])->assertCreated();

        $user = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        $this->assertGreaterThan(0, $user->tokens()->count());

        // 1. Unknown email returns 200 (no enumeration) and queues no mail
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'nobody@reset.ng',
        ])->assertOk();
        Mail::assertNotQueued(PasswordResetMail::class);

        // 2. Known email queues PasswordResetMail asynchronously with reset_url
        $capturedUrl = null;
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'amina@reset.ng',
        ])->assertOk();

        Mail::assertQueued(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$capturedUrl): bool {
            $capturedUrl = $mail->resetUrl;

            return $mail->hasTo('amina@reset.ng');
        });

        $this->assertNotNull($capturedUrl);
        parse_str((string) parse_url((string) $capturedUrl, PHP_URL_QUERY), $query);
        $plainToken = (string) ($query['token'] ?? '');
        $this->assertNotEmpty($plainToken);

        // 3. Invalid token rejected
        $this->postJson('/api/auth/reset-password', [
            'email' => 'amina@reset.ng',
            'token' => str_repeat('x', 64),
            'password' => 'newsecret123',
            'password_confirmation' => 'newsecret123',
        ])->assertStatus(422);

        // 4. Valid token resets password, revokes existing Sanctum tokens, and deletes token
        $this->postJson('/api/auth/reset-password', [
            'email' => 'amina@reset.ng',
            'token' => $plainToken,
            'password' => 'newsecret123',
            'password_confirmation' => 'newsecret123',
        ])->assertOk();

        $this->assertSame(0, $user->fresh()->tokens()->count());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'amina@reset.ng']);
        Mail::assertQueued(PasswordChangedMail::class, fn (PasswordChangedMail $mail) => $mail->hasTo('amina@reset.ng'));

        // 5. Token cannot be reused
        $this->postJson('/api/auth/reset-password', [
            'email' => 'amina@reset.ng',
            'token' => $plainToken,
            'password' => 'anothersecret123',
            'password_confirmation' => 'anothersecret123',
        ])->assertStatus(422);

        // 6. Login works with new password and fails with old password
        $this->postJson('/api/auth/login', [
            'email' => 'amina@reset.ng',
            'password' => 'oldsecret123',
        ])->assertStatus(401);

        $this->postJson('/api/auth/login', [
            'email' => 'amina@reset.ng',
            'password' => 'newsecret123',
        ])->assertOk();
    }

    public function test_expired_password_reset_token_is_rejected(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/register', [
            'name' => 'Ibrahim Bello',
            'email' => 'ibrahim@reset.ng',
            'password' => 'oldsecret123',
            'business_name' => 'Bello Exports',
        ])->assertCreated();

        $capturedUrl = null;
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'ibrahim@reset.ng',
        ])->assertOk();

        Mail::assertQueued(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$capturedUrl): bool {
            $capturedUrl = $mail->resetUrl;

            return true;
        });

        parse_str((string) parse_url((string) $capturedUrl, PHP_URL_QUERY), $query);
        $plainToken = (string) ($query['token'] ?? '');

        // Backdate created_at beyond 60-minute TTL
        DB::table('password_reset_tokens')
            ->where('email', 'ibrahim@reset.ng')
            ->update(['created_at' => now()->subMinutes(65)]);

        $this->postJson('/api/auth/reset-password', [
            'email' => 'ibrahim@reset.ng',
            'token' => $plainToken,
            'password' => 'newsecret123',
            'password_confirmation' => 'newsecret123',
        ])->assertStatus(422);
    }

    public function test_authenticated_password_update_sends_confirmation_email(): void
    {
        Mail::fake();

        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Ngozi Okonkwo',
            'email' => 'ngozi@updatepw.ng',
            'password' => 'oldsecret123',
            'business_name' => 'Ngozi Studios',
        ])->assertCreated();

        $user = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/password', [
            'current_password' => 'oldsecret123',
            'password' => 'updatedsecret456',
            'password_confirmation' => 'updatedsecret456',
        ])->assertOk();

        Mail::assertQueued(PasswordChangedMail::class, fn (PasswordChangedMail $mail) => $mail->hasTo('ngozi@updatepw.ng'));
    }
}
