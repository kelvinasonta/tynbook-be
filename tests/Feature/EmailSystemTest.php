<?php

namespace Tests\Feature;

use Modules\Notifications\Mail\DatabaseTemplateMail;
use Modules\Notifications\Mail\EmailVerificationMail;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_db_email_templates_override_preview_test_send_reset_and_mailable_resolution(): void
    {
        Mail::fake();

        $res = $this->postJson('/api/auth/register', [
            'name' => 'Ada Okafor',
            'email' => 'email-sys@collect.ng',
            'password' => 'secret1234',
            'business_name' => 'Ada Studio',
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        Sanctum::actingAs($user);

        // 1. Default templates are seeded in DB
        $list = $this->getJson('/api/email/templates')->assertOk();
        $this->assertGreaterThanOrEqual(4, count($list->json('templates')));

        // 2. Customize invoice_issued template in DB
        $this->putJson('/api/email/templates/invoice_issued', [
            'subject' => 'Custom Invoice {{invoice_number}} for {{customer_name}}',
            'body_html' => '<p>Hi {{customer_name}}, pay {{amount}} here: {{payment_link}}</p>',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('template.is_customized', true);

        // 3. Preview renders customized DB template
        $this->postJson('/api/email/templates/invoice_issued/preview', [])
            ->assertOk()
            ->assertJsonPath('subject', 'Custom Invoice INV-2026-0042 for Ada Okafor');

        // 4. Send test email -> dispatches DatabaseTemplateMail & logs in email_logs
        $this->postJson('/api/email/templates/invoice_issued/test', [
            'recipient_email' => 'client@example.com',
        ])->assertOk()->assertJsonPath('log.status', 'sent');

        Mail::assertSent(DatabaseTemplateMail::class, function (DatabaseTemplateMail $mail): bool {
            return str_contains($mail->emailSubject, 'Custom Invoice INV-2026-0042');
        });

        $this->getJson('/api/email/logs')
            ->assertOk()
            ->assertJsonCount(1, 'logs');

        // 5. Reset reverts to platform default
        $this->postJson('/api/email/templates/invoice_issued/reset', [])
            ->assertOk()
            ->assertJsonPath('template.is_customized', false);

        // 6. System Mailable resolves from DB email_templates
        $mailable = new EmailVerificationMail($user, '123456', 'https://collect.ng/verify');
        $this->assertSame('Verify your TynBook email address', $mailable->envelope()->subject);
    }

    public function test_personal_and_promotional_mail_send_and_log(): void
    {
        Mail::fake();

        $res = $this->postJson('/api/auth/register', [
            'name' => 'Kemi Adeyemi',
            'email' => 'promo-owner@collect.ng',
            'password' => 'secret1234',
            'business_name' => 'Kemi Ventures',
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        Sanctum::actingAs($user);

        $cust1 = $this->postJson('/api/customers', [
            'name' => 'Chidi Eze',
            'email' => 'chidi@acme.ng',
            'phone' => '08031112222',
        ])->assertCreated()->json('customer');

        $this->postJson('/api/customers', [
            'name' => 'Zainab Bello',
            'email' => 'zainab@zenith.ng',
            'phone' => '08032223333',
        ])->assertCreated();

        // Personal mail to a specific customer
        $this->postJson('/api/email/send', [
            'type' => 'personal',
            'audience' => 'single_customer',
            'customer_id' => $cust1['id'],
            'subject' => 'Follow-up from {{business_name}}',
            'message' => 'Hello {{customer_name}}, checking in on your order.',
        ])
            ->assertOk()
            ->assertJsonPath('sent_count', 1)
            ->assertJsonPath('logs.0.template_slug', 'personal_mail');

        Mail::assertSent(DatabaseTemplateMail::class, fn ($m) => $m->hasTo('chidi@acme.ng')
            && $m->emailSubject === 'Follow-up from Kemi Ventures');

        // Promotional mail to all customers
        $this->postJson('/api/email/send', [
            'type' => 'promotional',
            'audience' => 'all_customers',
            'subject' => '20% Off This Week at {{business_name}}',
            'message' => 'Hi {{customer_name}}, enjoy 20% off all renewals!',
        ])
            ->assertOk()
            ->assertJsonPath('sent_count', 2)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('logs.0.template_slug', 'promotional_mail');

        Mail::assertSent(DatabaseTemplateMail::class, fn ($m) => $m->hasTo('zainab@zenith.ng'));
    }
}
