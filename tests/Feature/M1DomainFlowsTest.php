<?php

namespace Tests\Feature;

use Modules\Notifications\Mail\EmailVerificationMail;
use Modules\Notifications\Mail\InvoiceChaserMail;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\RecurringBill;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\ChaserService;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class M1DomainFlowsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Business}
     */
    private function registerWorkspace(string $email, string $bizName, string $plan = 'starter'): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Owner '.$bizName,
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();

        if ($plan !== 'starter') {
            $user->forceFill([
                'plan' => $plan,
                'subscription_status' => 'active',
            ])->save();
            $business->forceFill([
                'plan' => $plan,
                'subscription_status' => 'active',
            ])->save();
        }

        return [$user->fresh(), $business->fresh()];
    }

    public function test_sales_orders_hydrate_invoice_and_customer_uuids_and_enforce_credit_limit(): void
    {
        if (! \Nwidart\Modules\Facades\Module::isEnabled('Crm')) {
            $this->markTestSkipped('Crm module is disabled for MVP.');
        }

        [$owner, $business] = $this->registerWorkspace('sales-m1@tynbook.ng', 'Sales Order Co', 'growth');
        Sanctum::actingAs($owner);

        // Tight credit limit customer (block mode)
        $blockedCustomerRes = $this->postJson('/api/customers', [
            'name' => 'Capped Buyer',
            'phone' => '08031110001',
            'credit_limit_kobo' => 50_000_00,
            'credit_limit_mode' => 'block',
        ])->assertCreated();
        $blockedCustomerId = $blockedCustomerRes->json('customer.id');

        $soBlockedId = $this->postJson('/api/sales-orders', [
            'customer_id' => $blockedCustomerId,
            'order_date' => now()->toDateString(),
            'items' => [[
                'description' => 'Bulk Cement',
                'quantity' => 1,
                'unit_price_kobo' => 150_000_00,
            ]],
        ])->assertCreated()->json('sales_order.id');

        $this->postJson("/api/sales-orders/{$soBlockedId}/convert-to-invoice")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CREDIT_LIMIT_EXCEEDED');

        // Normal customer within limit
        $okCustomerRes = $this->postJson('/api/customers', [
            'name' => 'Trusted Buyer',
            'phone' => '08031110002',
            'credit_limit_kobo' => 500_000_00,
            'credit_limit_mode' => 'block',
        ])->assertCreated();
        $okCustomerId = $okCustomerRes->json('customer.id');
        $okCustomerUuid = $okCustomerRes->json('customer.uuid');

        $soOkId = $this->postJson('/api/sales-orders', [
            'customer_id' => $okCustomerId,
            'order_date' => now()->toDateString(),
            'items' => [[
                'description' => 'Advisory Hardware',
                'quantity' => 1,
                'unit_price_kobo' => 100_000_00,
            ]],
        ])->assertCreated()->json('sales_order.id');

        $convertRes = $this->postJson("/api/sales-orders/{$soOkId}/convert-to-invoice")
            ->assertCreated();
        $invoiceUuid = $convertRes->json('invoice.uuid');
        $this->assertNotEmpty($invoiceUuid);

        // List endpoint hydrates customer.uuid, invoice_uuid, and invoice.uuid
        $listRes = $this->getJson('/api/sales-orders')->assertOk();
        $convertedOrder = collect($listRes->json('sales_orders'))
            ->firstWhere('id', $soOkId);
        $this->assertNotNull($convertedOrder);
        $this->assertSame($invoiceUuid, $convertedOrder['invoice_uuid']);
        $this->assertSame($invoiceUuid, $convertedOrder['invoice']['uuid']);
        $this->assertSame($okCustomerUuid, $convertedOrder['customer']['uuid']);

        // Show endpoint hydrates customer.uuid, invoice_uuid, and invoice.uuid
        $this->getJson("/api/sales-orders/{$soOkId}")
            ->assertOk()
            ->assertJsonPath('sales_order.invoice_uuid', $invoiceUuid)
            ->assertJsonPath('sales_order.invoice.uuid', $invoiceUuid)
            ->assertJsonPath('invoice.uuid', $invoiceUuid)
            ->assertJsonPath('customer.uuid', $okCustomerUuid);
    }

    public function test_full_archive_zip_allows_non_owner_administrator_and_forbids_staff(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [$owner, $business] = $this->registerWorkspace('archive-m1@tynbook.ng', 'Archive Org Ltd', 'growth');

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);

        $adminRole = $roles->resolveRole($business, 'administrator');
        $adminUser = User::factory()->create(['email' => 'admin-m1@tynbook.ng']);
        $business->users()->attach($adminUser->id, [
            'role' => 'administrator',
            'role_id' => $adminRole?->id,
            'status' => 'active',
        ]);
        $adminUser->forceFill(['active_business_id' => $business->id])->save();

        $staffRole = $roles->resolveRole($business, 'staff');
        $staffUser = User::factory()->create(['email' => 'staff-m1@tynbook.ng']);
        $business->users()->attach($staffUser->id, [
            'role' => 'staff',
            'role_id' => $staffRole?->id,
            'status' => 'active',
        ]);
        $staffUser->forceFill(['active_business_id' => $business->id])->save();

        // Staff lacks settings.manage -> 403
        Sanctum::actingAs($staffUser);
        $this->get('/api/exports/full-archive.zip')->assertForbidden();

        // Non-owner administrator has settings.manage -> 200 valid ZIP
        Sanctum::actingAs($adminUser);
        $res = $this->get('/api/exports/full-archive.zip')->assertOk();
        $zipPath = $res->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);
        $this->assertNotFalse($zip->locateName('organization.json'));
        $zip->close();
    }

    public function test_recurring_bills_pause_guard_mark_paid_decision_and_artisan_schedule(): void
    {
        [$owner, $business] = $this->registerWorkspace('bills-m1@tynbook.ng', 'Payables Co', 'growth');
        Sanctum::actingAs($owner);

        $today = now()->toDateString();

        $createRes = $this->postJson('/api/finance/recurring-bills', [
            'title' => 'Ikeja Office Rent',
            'category' => 'rent',
            'vendor_name' => 'Alpha Estates Ltd',
            'amount_kobo' => 250_000_00,
            'tax_kobo' => 0,
            'frequency' => 'monthly',
            'next_run_date' => $today,
            'notes' => 'Monthly lease',
        ])->assertCreated();
        $billId = $createRes->json('recurring_bill.id');

        // Pause the recurring bill -> manual run rejected with 422
        $this->patchJson("/api/finance/recurring-bills/{$billId}/toggle")
            ->assertOk()
            ->assertJsonPath('recurring_bill.is_active', false);

        $this->postJson("/api/finance/recurring-bills/{$billId}/run")
            ->assertStatus(422)
            ->assertJsonStructure(['message']);

        // Resume the recurring bill -> artisan command generates the due bill & advances next_run_date
        $this->patchJson("/api/finance/recurring-bills/{$billId}/toggle")
            ->assertOk()
            ->assertJsonPath('recurring_bill.is_active', true);

        $this->artisan('tynbook:run-recurring-bills', ['--business' => $business->id])
            ->assertSuccessful();

        $tenancy = app(TenantDatabaseManager::class);
        $tenancy->runForBusiness($business, function () use ($billId, $today): void {
            $generatedBill = Expense::where('entry_type', 'bill')
                ->where('title', 'Ikeja Office Rent')
                ->first();
            $this->assertNotNull($generatedBill);
            $this->assertSame(250_000_00, $generatedBill->amount_kobo);
            $this->assertSame($today, $generatedBill->due_date?->toDateString());

            $schedule = RecurringBill::where('uuid', $billId)->firstOrFail();
            $this->assertNotNull($schedule->last_run_at);
            $this->assertSame(
                Carbon::parse($today)->addMonthNoOverflow()->toDateString(),
                $schedule->next_run_date?->toDateString()
            );
        });

        // Running command again immediately does not create a duplicate bill
        $this->artisan('tynbook:run-recurring-bills', ['--business' => $business->id])
            ->assertSuccessful();

        $generatedExpenseId = $tenancy->runForBusiness($business, function (): int {
            $this->assertSame(1, Expense::where('entry_type', 'bill')->where('title', 'Ikeja Office Rent')->count());

            return (int) Expense::where('entry_type', 'bill')->where('title', 'Ikeja Office Rent')->value('id');
        });

        // DecideExpenseRequest accepts decision='paid'
        $this->postJson("/api/finance/expenses/{$generatedExpenseId}/decide", [
            'decision' => 'paid',
        ])->assertOk()->assertJsonPath('expense.status', 'paid');
    }

    public function test_starter_chaser_defaults_plan_gates_and_retry_trusted_frontend_url(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        [$owner, $starterBiz] = $this->registerWorkspace('chaser-m1@tynbook.ng', 'Starter Chasers Ltd', 'starter');
        Sanctum::actingAs($owner);

        // Starter default rules must all be 'email'
        $rulesRes = $this->getJson('/api/chasers/rules')->assertOk();
        $rules = $rulesRes->json('rules');
        $this->assertCount(4, $rules);
        foreach ($rules as $rule) {
            $this->assertSame('email', $rule['channel']);
        }

        $firstEmailRuleUuid = $rules[0]['id'];

        // Starter cannot create custom rules (email or whatsapp) -> 402
        $this->postJson('/api/chasers/rules', [
            'name' => 'Custom Email Rule',
            'trigger_days_offset' => 14,
            'channel' => 'email',
            'template_body' => 'Custom body {{invoice_number}}',
        ])->assertStatus(402)->assertJsonPath('upgrade_required', true);

        // Starter cannot edit rule channel/template/offset -> 402
        $this->patchJson("/api/chasers/rules/{$firstEmailRuleUuid}", [
            'channel' => 'whatsapp',
        ])->assertStatus(402)->assertJsonPath('upgrade_required', true);

        $this->patchJson("/api/chasers/rules/{$firstEmailRuleUuid}", [
            'template_body' => 'Hacked template',
        ])->assertStatus(402)->assertJsonPath('upgrade_required', true);

        // Starter CAN toggle is_active on its default email rules
        $this->patchJson("/api/chasers/rules/{$firstEmailRuleUuid}", [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('rule.is_active', false);

        $this->patchJson("/api/chasers/rules/{$firstEmailRuleUuid}", [
            'is_active' => true,
        ])->assertOk()->assertJsonPath('rule.is_active', true);

        // Starter cannot re-enable a legacy whatsapp rule or retry a whatsapp log -> 402
        $waRule = ChaserRule::create([
            'business_id' => $starterBiz->id,
            'name' => 'Legacy WA Rule',
            'event_type' => 'payment_reminder',
            'trigger_days_offset' => 1,
            'channel' => 'whatsapp',
            'template_body' => 'Pay {{invoice_number}}',
            'is_active' => false,
        ]);

        $this->patchJson("/api/chasers/rules/{$waRule->uuid}", ['is_active' => true])
            ->assertStatus(402)
            ->assertJsonPath('upgrade_required', true);

        $customer = Customer::create([
            'business_id' => $starterBiz->id,
            'name' => 'Adaeze Client',
            'email' => 'adaeze@client.ng',
            'phone' => '08031234567',
        ]);

        $invoice = Invoice::create([
            'business_id' => $starterBiz->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-CHK-001',
            'public_token' => 'tok_chk_001',
            'issue_date' => now()->subDays(5)->toDateString(),
            'due_date' => now()->toDateString(),
            'subtotal_kobo' => 100_000,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 100_000,
            'net_payable_kobo' => 100_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        $waLog = ChaserLog::create([
            'business_id' => $starterBiz->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'event_type' => 'payment_reminder',
            'idempotency_key' => sha1('starter-wa-log'),
            'recipient' => '2348031234567',
            'message_preview' => 'Pay now',
            'status' => ChaserLog::STATUS_FAILED,
            'sent_at' => now(),
        ]);

        $this->postJson("/api/chasers/logs/{$waLog->uuid}/retry")
            ->assertStatus(402)
            ->assertJsonPath('upgrade_required', true);

        // Retrying an email log strips untrusted frontend_url using resolveTrustedFrontendUrl
        $emailLog = ChaserLog::create([
            'business_id' => $starterBiz->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'channel' => 'email',
            'event_type' => 'payment_reminder',
            'idempotency_key' => sha1('starter-email-log'),
            'recipient' => 'adaeze@client.ng',
            'message_preview' => 'Friendly email reminder',
            'status' => ChaserLog::STATUS_FAILED,
            'sent_at' => now(),
        ]);

        $this->postJson("/api/chasers/logs/{$emailLog->uuid}/retry", [
            'frontend_url' => 'https://phishing.attacker.example',
        ])->assertOk()->assertJsonPath('log.status', ChaserLog::STATUS_SENT);

        $expectedBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        Mail::assertSent(InvoiceChaserMail::class, function (InvoiceChaserMail $mail) use ($expectedBase, $invoice): bool {
            return $mail->paymentLink === "{$expectedBase}/i/{$invoice->public_token}"
                && ! str_contains($mail->paymentLink, 'attacker.example');
        });

        // Upgrade to Growth -> custom rules & WhatsApp/SMS channels are allowed
        $owner->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();
        $starterBiz->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();

        $customRuleUuid = $this->postJson('/api/chasers/rules', [
            'name' => 'Growth SMS Follow-up',
            'trigger_days_offset' => 10,
            'channel' => 'sms',
            'template_body' => 'Growth SMS {{invoice_number}}',
        ])->assertCreated()->json('rule.id');

        $this->patchJson("/api/chasers/rules/{$customRuleUuid}", [
            'channel' => 'whatsapp',
            'template_body' => 'Updated Growth WA {{invoice_number}}',
        ])->assertOk()
            ->assertJsonPath('rule.channel', 'whatsapp')
            ->assertJsonPath('rule.template_body', 'Updated Growth WA {{invoice_number}}');

        // Zero-arg ChaserService instantiation remains compatible with CreateUserAction
        $zeroArgChaser = new ChaserService();
        $this->assertInstanceOf(ChaserService::class, $zeroArgChaser);
    }

    public function test_public_transfer_proof_rejects_non_invoice_credit_pending_and_settled_documents_with_422(): void
    {
        [$owner, $business] = $this->registerWorkspace('proof-m1@tynbook.ng', 'Proof Guards Ltd');

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Public Payer',
            'phone' => '08035556666',
        ]);

        $baseAttrs = [
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 50_000_00,
            'vat_rate' => 0,
            'vat_kobo' => 0,
            'wht_rate' => 0,
            'wht_kobo' => 0,
            'total_kobo' => 50_000_00,
            'net_payable_kobo' => 50_000_00,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ];

        $quotation = Invoice::create([
            ...$baseAttrs,
            'document_type' => Invoice::DOC_QUOTATION,
            'invoice_number' => 'QUO-M1-001',
            'public_token' => 'tok_quo_m1',
        ]);

        $proforma = Invoice::create([
            ...$baseAttrs,
            'document_type' => Invoice::DOC_PROFORMA,
            'invoice_number' => 'PRO-M1-001',
            'public_token' => 'tok_pro_m1',
        ]);

        $creditPending = Invoice::create([
            ...$baseAttrs,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-M1-CP',
            'public_token' => 'tok_cp_m1',
            'credit_approval_status' => Invoice::CREDIT_PENDING,
        ]);

        $paid = Invoice::create([
            ...$baseAttrs,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-M1-PAID',
            'public_token' => 'tok_paid_m1',
            'paid_kobo' => 50_000_00,
            'status' => Invoice::STATUS_PAID,
        ]);

        $formal = Invoice::create([
            ...$baseAttrs,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-M1-OK',
            'public_token' => 'tok_ok_m1',
        ]);

        $payload = [
            'amount_kobo' => 50_000_00,
            'payer_name' => 'Public Payer',
            'reference' => 'NIP-PROOF-123',
        ];

        $this->postJson("/api/public/invoices/{$quotation->public_token}/transfer-proof", $payload)->assertStatus(422);
        $this->postJson("/api/public/invoices/{$proforma->public_token}/transfer-proof", $payload)->assertStatus(422);
        $this->postJson("/api/public/invoices/{$creditPending->public_token}/transfer-proof", $payload)->assertStatus(422);
        $this->postJson("/api/public/invoices/{$paid->public_token}/transfer-proof", $payload)->assertStatus(422);

        $this->postJson("/api/public/invoices/{$formal->public_token}/transfer-proof", $payload)
            ->assertCreated()
            ->assertJsonPath('payment.status', Payment::STATUS_PENDING);
    }

    public function test_auth_register_dispatches_email_verification_with_trusted_frontend_url(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/register', [
            'name' => 'Ngozi Founder',
            'email' => 'ngozi-verify@tynbook.ng',
            'password' => 'password123',
            'business_name' => 'Ngozi Textiles Ltd',
            'frontend_url' => 'https://evil-redirect.example',
        ])->assertCreated();

        $expectedBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        Mail::assertQueued(EmailVerificationMail::class, function (EmailVerificationMail $mail) use ($expectedBase): bool {
            return $mail->hasTo('ngozi-verify@tynbook.ng')
                && str_starts_with($mail->verifyUrl, "{$expectedBase}/verify-email?")
                && ! str_contains($mail->verifyUrl, 'evil-redirect.example');
        });
    }
}
