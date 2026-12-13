<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Tests\TestCase;

class LoginAttemptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_view_their_failed_and_successful_login_attempts(): void
    {
        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Femi Adeola',
            'email' => 'femi@attempts.ng',
            'password' => 'correctpass123',
            'business_name' => 'Femi Tech Ltd',
        ])->assertCreated();

        $user = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();

        // Two failed attempts
        $this->postJson('/api/auth/login', [
            'email' => 'femi@attempts.ng',
            'password' => 'wrongpass1',
        ])->assertStatus(401);

        $this->postJson('/api/auth/login', [
            'email' => 'femi@attempts.ng',
            'password' => 'wrongpass2',
        ])->assertStatus(401);

        // One successful attempt
        $this->postJson('/api/auth/login', [
            'email' => 'femi@attempts.ng',
            'password' => 'correctpass123',
        ])->assertOk();

        Sanctum::actingAs($user);

        // All attempts
        $this->getJson('/api/auth/login-attempts')
            ->assertOk()
            ->assertJsonCount(3, 'attempts')
            ->assertJsonPath('summary.failed_last_24h', 2)
            ->assertJsonPath('summary.total_failed', 2);

        // Filtered to failed only
        $this->getJson('/api/auth/login-attempts?status=failed')
            ->assertOk()
            ->assertJsonCount(2, 'attempts')
            ->assertJsonPath('attempts.0.successful', false)
            ->assertJsonPath('attempts.0.failure_reason', 'invalid_credentials');
    }
}
