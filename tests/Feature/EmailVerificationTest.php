<?php

namespace Tests\Feature;

use Modules\Auth\Actions\CreateUserAction;
use Modules\Auth\Actions\SendEmailVerificationAction;
use Modules\Auth\Data\RegisterData;
use Modules\Notifications\Mail\EmailVerificationMail;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Auth\Services\RegisterService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_verify_email_with_six_digit_code(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create([
            'email' => 'verify-code@example.com',
        ]);

        app(SendEmailVerificationAction::class)->execute($user);

        $sentCode = null;
        Mail::assertQueued(EmailVerificationMail::class, function (EmailVerificationMail $mail) use ($user, &$sentCode): bool {
            if ($mail->user->is($user)) {
                $sentCode = $mail->code;
                return strlen($mail->code) === 6 && str_contains($mail->verifyUrl, '/verify-email?token=');
            }
            return false;
        });

        $this->assertNotNull($sentCode);

        $this->postJson('/api/auth/email/verify', [
            'email' => 'VERIFY-CODE@example.com',
            'code' => $sentCode,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Email verified successfully.');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_user_can_verify_email_with_token(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create([
            'email' => 'verify-token@example.com',
        ]);

        app(SendEmailVerificationAction::class)->execute($user, 'http://localhost:5173');

        $sentToken = null;
        Mail::assertQueued(EmailVerificationMail::class, function (EmailVerificationMail $mail) use ($user, &$sentToken): bool {
            if ($mail->user->is($user)) {
                parse_str((string) parse_url($mail->verifyUrl, PHP_URL_QUERY), $query);
                $sentToken = $query['token'] ?? null;
                return is_string($sentToken) && strlen($sentToken) === 64;
            }
            return false;
        });

        $this->assertNotNull($sentToken);

        $this->postJson('/api/auth/email/verify', [
            'email' => $user->email,
            'token' => $sentToken,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Email verified successfully.');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_invalid_verification_code_locks_out_after_max_attempts(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create([
            'email' => 'attempts@example.com',
        ]);

        app(SendEmailVerificationAction::class)->execute($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/email/verify', [
                'email' => $user->email,
                'code' => '000000',
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/email/verify', [
            'email' => $user->email,
            'code' => '000000',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_resend_queues_mail_only_for_unverified_user(): void
    {
        Mail::fake();

        $unverified = User::factory()->unverified()->create([
            'email' => 'unverified@example.com',
        ]);
        $verified = User::factory()->create([
            'email' => 'verified@example.com',
        ]);

        $this->postJson('/api/auth/email/resend', [
            'email' => $unverified->email,
        ])->assertOk();

        Mail::assertQueued(EmailVerificationMail::class, 1);

        $this->postJson('/api/auth/email/resend', [
            'email' => $verified->email,
        ])->assertOk();

        $this->postJson('/api/auth/email/resend', [
            'email' => 'missing@example.com',
        ])->assertOk();

        Mail::assertQueued(EmailVerificationMail::class, 1);
    }

    public function test_register_service_dispatches_email_verification(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create([
            'email' => 'ada@example.com',
        ]);
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Analytical Engines Ltd',
            'email' => 'ada@example.com',
            'phone' => '08012345678',
        ]);

        $createUserAction = Mockery::mock(CreateUserAction::class);
        $createUserAction->shouldReceive('execute')->once()->andReturn([$user, $business]);

        $tenancy = Mockery::mock(TenantDatabaseManager::class);
        $tenancy->shouldReceive('provision')->once()->with($business)->andReturn($business);

        $this->app->instance(CreateUserAction::class, $createUserAction);
        $this->app->instance(TenantDatabaseManager::class, $tenancy);

        $data = RegisterData::fromArray([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'business_name' => 'Analytical Engines Ltd',
            'phone' => '08012345678',
            'currency' => 'NGN',
            'timezone' => 'Africa/Lagos',
            'password' => 'secret1234',
        ]);

        [$createdUser, $provisionedBusiness, $token] = app(RegisterService::class)->execute($data);

        $this->assertTrue($createdUser->is($user));
        $this->assertTrue($provisionedBusiness->is($business));
        $this->assertNotEmpty($token);

        Mail::assertQueued(EmailVerificationMail::class, function (EmailVerificationMail $mail) use ($user): bool {
            return $mail->user->is($user);
        });
    }
}
