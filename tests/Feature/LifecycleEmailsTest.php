<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Actions\SendEmailVerificationAction;
use Modules\Auth\Actions\VerifyEmailAction;
use Modules\Auth\Data\VerifyEmailData;
use Modules\Auth\Models\User;
use Modules\Auth\Services\TwoFactorService;
use Modules\Customers\Models\Customer;
use Modules\Documents\Actions\CreateSupportTicketAction;
use Modules\Documents\Data\StoreSupportTicketData;
use Modules\Finance\Actions\DecideExpenseAction;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Invoicing\Actions\SendQuoteAction;
use Modules\Invoicing\Actions\VoidInvoiceAction;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceItem;
use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Notifications\Mail\QueuedTemplatedMail;
use Modules\Notifications\Models\EmailLog;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Payments\Actions\RecordPaymentAction;
use Modules\Payments\Actions\SubmitTransferProofAction;
use Modules\Payments\Actions\VerifyPaymentAction;
use Modules\Subscription\Actions\CancelSubscriptionAction;
use Modules\Subscription\Data\CancelSubscriptionData;
use Modules\Workspace\Actions\RemoveMemberAction;
use Modules\Workspace\Actions\UpdateMemberRoleAction;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class LifecycleEmailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_template_service_registers_all_lifecycle_templates_and_queues_logs(): void
    {
        Mail::fake();

        $service = app(EmailTemplateService::class);
        $slugs = array_column($service->defaultDefinitions(), 'slug');

        foreach ([
            'welcome_user',
            'two_factor_changed',
            'account_status_changed',
            'approval_decided',
            'team_invitation_accepted',
            'team_member_updated',
            'workflow_notification',
            'payment_proof_alert',
            'payment_failed_or_rejected',
            'invoice_voided',
            'quote_responded',
            'expense_decided',
            'subscription_payment_failed',
            'subscription_trial_ending',
            'subscription_cancelled',
            'subscription_downgraded',
            'support_ticket_created',
            'support_ticket_replied',
            'data_export_ready',
            'data_export_failed',
            'new_device_login',
        ] as $expectedSlug) {
            $this->assertContains($expectedSlug, $slugs);
        }

        $log = $service->queue('client@acme.ng', 'welcome_user', [
            'user_name' => 'Amina',
            'dashboard_url' => 'http://localhost:5173/dashboard',
        ]);

        $this->assertSame('queued', $log->status);
        $this->assertSame('welcome_user', $log->template_slug);
        Mail::assertQueued(QueuedTemplatedMail::class, fn (QueuedTemplatedMail $mail) => $mail->hasTo('client@acme.ng'));
    }

    public function test_auth_lifecycle_emails_are_queued_for_verification_2fa_and_suspension(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create(['email' => 'amina@tynbook.ng', 'name' => 'Amina Bello']);
        $admin = User::factory()->create(['is_super_admin' => true]);

        // 1. Verify email -> queues welcome_user
        $sentCode = null;
        $sendAction = app(SendEmailVerificationAction::class);
        $sendAction->execute($user);
        Mail::assertQueued(\Modules\Notifications\Mail\EmailVerificationMail::class, function ($mail) use (&$sentCode) {
            $sentCode = $mail->code;

            return true;
        });

        app(VerifyEmailAction::class)->execute(VerifyEmailData::fromArray([
            'email' => $user->email,
            'code' => $sentCode,
        ]));

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'amina@tynbook.ng',
            'template_slug' => 'welcome_user',
        ]);

        // 2. 2FA enable + disable -> queues two_factor_changed
        $twoFactor = app(TwoFactorService::class);
        $setup = $twoFactor->provision($user->fresh());
        $decode = new \ReflectionMethod($twoFactor, 'base32Decode');
        $hotp = new \ReflectionMethod($twoFactor, 'hotp');
        $binaryKey = $decode->invoke($twoFactor, $setup['secret']);
        $code = $hotp->invoke($twoFactor, $binaryKey, (int) floor(time() / 30));
        $twoFactor->confirm($user->fresh(), $code, '127.0.0.1');
        $twoFactor->disable($user->fresh(), '127.0.0.1');

        $this->assertSame(2, EmailLog::where('recipient_email', 'amina@tynbook.ng')
            ->where('template_slug', 'two_factor_changed')
            ->count());

        // 3. Super admin suspend -> queues account_status_changed
        $this->actingAs($admin)->patchJson("/api/admin/users/{$user->uuid}", [
            'is_suspended' => true,
        ])->assertOk();

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'amina@tynbook.ng',
            'template_slug' => 'account_status_changed',
        ]);
    }

    public function test_workspace_member_role_and_removal_queue_emails(): void
    {
        Mail::fake();

        $owner = User::factory()->create(['email' => 'owner@biz.ng']);
        $member = User::factory()->create(['email' => 'staff@biz.ng']);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Biz Ltd',
            'slug' => 'biz-ltd',
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        app(RoleService::class)->ensureDefaultRoles($business);
        $business->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);
        $business->users()->attach($member->id, ['role' => 'staff', 'status' => 'active']);

        app(UpdateMemberRoleAction::class)->execute($business, $owner, $member, 'accountant', '127.0.0.1');
        app(RemoveMemberAction::class)->execute($business, $owner, $member, '127.0.0.1');

        $this->assertSame(2, EmailLog::where('recipient_email', 'staff@biz.ng')
            ->where('template_slug', 'team_member_updated')
            ->count());
    }

    public function test_invoicing_and_payment_lifecycle_emails_are_dispatched(): void
    {
        Mail::fake();

        $owner = User::factory()->create(['email' => 'owner@pay.ng']);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Pay Co',
            'slug' => 'pay-co',
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        $business->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Chidi Okafor',
            'email' => 'chidi@client.ng',
            'phone' => '+2348000000001',
        ]);

        // 1. Quote uses quote_sent template
        $quote = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'invoice_number' => 'QT-2026-0001',
            'public_token' => \Illuminate\Support\Str::random(32),
            'document_type' => Invoice::DOC_QUOTATION,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'subtotal_kobo' => 100000,
            'total_kobo' => 100000,
            'net_payable_kobo' => 100000,
            'balance_due_kobo' => 100000,
            'status' => Invoice::STATUS_DRAFT,
            'approval_status' => Invoice::APPROVAL_PENDING,
        ]);
        InvoiceItem::create([
            'invoice_id' => $quote->id,
            'description' => 'Consulting',
            'quantity' => 1,
            'unit_price_kobo' => 100000,
            'line_total_kobo' => 100000,
        ]);
        app(SendQuoteAction::class)->execute($business, $quote, $owner, true, null, '127.0.0.1');
        Mail::assertSent(InvoiceEmailMail::class, fn (InvoiceEmailMail $m) => $m->templateSlug === 'quote_sent');

        // 2. Transfer proof -> customer confirmation + owner internal alert; rejection -> failed/rejected email
        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'invoice_number' => 'INV-2026-0001',
            'public_token' => \Illuminate\Support\Str::random(32),
            'document_type' => Invoice::DOC_INVOICE,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'subtotal_kobo' => 200000,
            'total_kobo' => 200000,
            'net_payable_kobo' => 200000,
            'balance_due_kobo' => 200000,
            'status' => Invoice::STATUS_SENT,
            'sent_at' => now(),
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Retainer',
            'quantity' => 1,
            'unit_price_kobo' => 200000,
            'line_total_kobo' => 200000,
        ]);

        $pendingPayment = app(SubmitTransferProofAction::class)->execute($invoice, [
            'amount_kobo' => 50000,
            'reference' => 'TRF-001',
            'payer_name' => 'Chidi Okafor',
        ]);

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'chidi@client.ng',
            'template_slug' => 'payment_proof_submitted',
        ]);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'owner@pay.ng',
            'template_slug' => 'payment_proof_alert',
        ]);

        app(VerifyPaymentAction::class)->execute($business, $pendingPayment, $owner, false);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'chidi@client.ng',
            'template_slug' => 'payment_failed_or_rejected',
        ]);

        // 3. Partial payment -> queues partial_payment_received
        $recordResult = app(RecordPaymentAction::class)->execute($business, $invoice->fresh(), $owner, [
            'amount_kobo' => 50000,
            'method' => 'cash',
            'reference' => 'CASH-001',
        ]);
        $this->assertIsArray($recordResult);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'chidi@client.ng',
            'template_slug' => 'partial_payment_received',
        ]);

        // 4. Voiding a sent invoice -> queues invoice_voided
        $sentUnpaid = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'invoice_number' => 'INV-2026-0002',
            'public_token' => \Illuminate\Support\Str::random(32),
            'document_type' => Invoice::DOC_INVOICE,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'subtotal_kobo' => 100000,
            'total_kobo' => 100000,
            'net_payable_kobo' => 100000,
            'balance_due_kobo' => 100000,
            'status' => Invoice::STATUS_SENT,
            'sent_at' => now(),
        ]);
        app(VoidInvoiceAction::class)->execute($business, $sentUnpaid, $owner, '127.0.0.1');
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'chidi@client.ng',
            'template_slug' => 'invoice_voided',
        ]);
    }

    public function test_subscription_support_and_expense_emails_are_queued(): void
    {
        Mail::fake();

        $owner = User::factory()->create(['email' => 'founder@saas.ng', 'plan' => 'growth', 'subscription_status' => 'active']);
        $staff = User::factory()->create(['email' => 'staff@saas.ng']);
        $admin = User::factory()->create(['email' => 'admin@tynbook.ng', 'is_super_admin' => true]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'SaaS Biz',
            'slug' => 'saas-biz',
            'plan' => 'growth',
            'subscription_status' => 'active',
        ]);
        $business->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);
        $business->users()->attach($staff->id, ['role' => 'staff', 'status' => 'active']);

        // 1. Subscription cancel
        app(CancelSubscriptionAction::class)->execute(
            $business,
            $owner,
            CancelSubscriptionData::fromRequest(['immediate' => true, 'reason' => 'Testing']),
            '127.0.0.1'
        );
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'founder@saas.ng',
            'template_slug' => 'subscription_cancelled',
        ]);

        // 2. Support ticket create + admin reply
        $ticket = app(CreateSupportTicketAction::class)->execute(
            $business,
            $staff,
            StoreSupportTicketData::fromRequest([
                'subject' => 'Need VAT report help',
                'category' => 'billing',
                'priority' => 'normal',
                'message' => 'How do I export VAT schedule?',
            ]),
            '127.0.0.1'
        );
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'staff@saas.ng',
            'template_slug' => 'support_ticket_created',
        ]);

        $this->actingAs($admin)->postJson("/api/admin/support-tickets/{$ticket->uuid}/reply", [
            'message' => 'You can export it under Finance > Tax Reports.',
            'status' => 'resolved',
        ])->assertCreated();
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'staff@saas.ng',
            'template_slug' => 'support_ticket_replied',
        ]);

        // 3. Expense decided
        $expense = Expense::create([
            'business_id' => $business->id,
            'created_by' => $staff->id,
            'expense_number' => 'EXP-'.uniqid(),
            'title' => 'Office Internet',
            'category' => 'operations',
            'amount_kobo' => 4500000,
            'expense_date' => now()->toDateString(),
            'status' => Expense::STATUS_PENDING,
        ]);
        app(DecideExpenseAction::class)->execute($business, $expense->id, $owner, [
            'decision' => Expense::STATUS_APPROVED,
            'decision_note' => 'Approved for payout',
        ], '127.0.0.1');
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'staff@saas.ng',
            'template_slug' => 'expense_decided',
        ]);
    }

    public function test_all_default_templates_render_and_scheduled_trial_and_chaser_variants_work(): void
    {
        Mail::fake();

        $service = app(EmailTemplateService::class);
        foreach ($service->defaultDefinitions() as $def) {
            $vars = array_fill_keys($def['variables'] ?? [], 'Sample Value');
            $rendered = $service->render($def['slug'], $vars);
            $this->assertNotEmpty($rendered['subject']);
            $this->assertNotEmpty($rendered['body_html']);
        }

        // Chaser variants: due soon, overdue, final notice
        $owner = User::factory()->create(['email' => 'trial@biz.ng']);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Trial Biz',
            'slug' => 'trial-biz',
            'plan' => 'growth',
            'subscription_status' => 'trialing',
            'trial_ends_at' => now()->addDays(2),
        ]);
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Adaeze',
            'email' => 'adaeze@client.ng',
            'phone' => '+2348000000009',
        ]);

        $soonInv = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'invoice_number' => 'INV-SOON-1',
            'public_token' => \Illuminate\Support\Str::random(32),
            'document_type' => Invoice::DOC_INVOICE,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(2)->toDateString(),
            'subtotal_kobo' => 10000,
            'total_kobo' => 10000,
            'net_payable_kobo' => 10000,
            'status' => Invoice::STATUS_SENT,
        ]);
        $finalInv = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'invoice_number' => 'INV-FINAL-1',
            'public_token' => \Illuminate\Support\Str::random(32),
            'document_type' => Invoice::DOC_INVOICE,
            'issue_date' => now()->subDays(30)->toDateString(),
            'due_date' => now()->subDays(20)->toDateString(),
            'subtotal_kobo' => 10000,
            'total_kobo' => 10000,
            'net_payable_kobo' => 10000,
            'status' => Invoice::STATUS_OVERDUE,
        ]);

        $soonMail = new \Modules\Notifications\Mail\InvoiceChaserMail($soonInv, 'Due soon', 'http://localhost:5173/i/1');
        $finalMail = new \Modules\Notifications\Mail\InvoiceChaserMail($finalInv, 'Final notice', 'http://localhost:5173/i/2');
        $this->assertStringContainsString('Friendly Reminder', $soonMail->envelope()->subject);
        $this->assertStringContainsString('Final Notice', $finalMail->envelope()->subject);

        // Trial ending scheduled command is idempotent
        $this->artisan('tynbook:notify-trial-ending')->assertSuccessful();
        $this->artisan('tynbook:notify-trial-ending')->assertSuccessful();

        $this->assertSame(1, EmailLog::where('business_id', $business->id)
            ->where('template_slug', 'subscription_trial_ending')
            ->count());
    }
}
