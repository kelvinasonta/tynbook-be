<?php

namespace Tests\Feature;

use Modules\Invoicing\Jobs\GenerateRecurringInvoiceJob;
use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\RecurringInvoiceService;
use Modules\Workspace\Services\RoleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecurringInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(string $plan = 'growth', string $name = 'Retainer Studio Ltd'): array
    {
        $normalizedPlan = $plan === 'growth' ? 'business' : $plan;
        $owner = User::factory()->create([
            'plan' => $normalizedPlan,
            'subscription_status' => 'active',
        ]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'email' => 'finance@retainerstudio.ng',
            'phone' => '+2348095551111',
            'default_vat_rate' => 7.5,
            'vat_registered' => true,
            'default_wht_rate' => 0,
            'plan' => $normalizedPlan,
            'subscription_status' => 'active',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Amaka Nwosu',
            'company_name' => 'Crestline Media Ltd',
            'email' => 'ap@crestlinemedia.ng',
            'phone' => '08023334455',
            'payment_terms_days' => 14,
        ]);

        return [$owner, $business, $customer];
    }

    private function schedulePayload(Customer $customer, array $overrides = []): array
    {
        return [
            'title' => 'Monthly Cloud Retainer',
            'customer_id' => $customer->id,
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'due_days' => 14,
            'auto_send_email' => true,
            'items' => [
                [
                    'description' => 'Managed Cloud Ops',
                    'quantity' => 1,
                    'unit_price_kobo' => 250_000_00,
                    'tax_treatment' => 'taxable',
                ],
            ],
            ...$overrides,
        ];
    }

    public function test_starter_plan_is_gated_with_402_while_growth_and_business_succeed(): void
    {
        [$starterOwner, $starterBiz, $starterCust] = $this->setupWorkspace('starter', 'Starter Biz');
        Sanctum::actingAs($starterOwner);

        $this->getJson('/api/recurring-invoices')->assertStatus(402);
        $this->postJson('/api/recurring-invoices', $this->schedulePayload($starterCust))->assertStatus(402);

        // Even if a schedule exists in DB, generate-now returns 402 on Starter plan
        $schedule = RecurringInvoice::create([
            'business_id' => $starterBiz->id,
            'customer_id' => $starterCust->id,
            'created_by' => $starterOwner->id,
            'title' => 'Legacy Retainer',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_billing_date' => now()->toDateString(),
            'due_days' => 14,
            'status' => RecurringInvoice::STATUS_ACTIVE,
            'items' => [
                ['description' => 'Support', 'quantity' => 1, 'unit_price_kobo' => 100_000_00],
            ],
        ]);
        $this->postJson("/api/recurring-invoices/{$schedule->uuid}/generate-now")->assertStatus(402);

        // Growth / Business succeeds
        app(\Modules\Subscription\Services\EntitlementService::class)->applyOwnerSubscriptionState(
            $starterOwner,
            ['plan' => 'business'],
            $starterBiz
        );
        $this->getJson('/api/recurring-invoices')->assertOk();
        $this->postJson('/api/recurring-invoices', $this->schedulePayload($starterCust))
            ->assertStatus(201);

        // Business succeeds
        [$bizOwner, , $bizCust] = $this->setupWorkspace('business', 'Business Tier Corp');
        Sanctum::actingAs($bizOwner);
        $this->postJson('/api/recurring-invoices', $this->schedulePayload($bizCust))
            ->assertStatus(201);
    }

    public function test_create_weekly_monthly_quarterly_yearly_and_custom_schedules_with_next_billing_date_progression(): void
    {
        Mail::fake();
        [$owner, , $customer] = $this->setupWorkspace('growth');
        Sanctum::actingAs($owner);

        $cases = [
            ['frequency' => 'weekly', 'start_date' => '2026-01-15', 'expected_next' => '2026-01-22'],
            ['frequency' => 'monthly', 'start_date' => '2026-01-31', 'expected_next' => '2026-02-28'],
            ['frequency' => 'quarterly', 'start_date' => '2026-01-31', 'expected_next' => '2026-04-30'],
            ['frequency' => 'yearly', 'start_date' => '2024-02-29', 'expected_next' => '2025-02-28'],
            ['frequency' => 'custom', 'custom_interval_days' => 10, 'start_date' => '2026-03-01', 'expected_next' => '2026-03-11'],
        ];

        $service = app(RecurringInvoiceService::class);

        foreach ($cases as $case) {
            $payload = $this->schedulePayload($customer, [
                'title' => "Schedule {$case['frequency']}",
                'frequency' => $case['frequency'],
                'start_date' => $case['start_date'],
                'auto_send_email' => false,
                ...(isset($case['custom_interval_days']) ? ['custom_interval_days' => $case['custom_interval_days']] : []),
            ]);

            $res = $this->postJson('/api/recurring-invoices', $payload)->assertStatus(201);
            $scheduleId = $res->json('recurring_invoice.id');
            $res->assertJsonPath('recurring_invoice.frequency', $case['frequency'])
                ->assertJsonPath('recurring_invoice.next_billing_date', $case['start_date']);

            $schedule = RecurringInvoice::where('uuid', $scheduleId)->firstOrFail();
            $invoice = $service->generateNextInvoice($schedule, $owner, 'http://localhost:5173', forceNow: true);
            $this->assertNotNull($invoice);
            $this->assertSame($case['expected_next'], Carbon::parse($schedule->fresh()->next_billing_date)->toDateString());
        }
    }

    public function test_artisan_run_recurring_sync_and_generate_now_create_invoice_email_pdf_logs_and_advance_date(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        [$owner, $business, $customer] = $this->setupWorkspace('growth');
        Sanctum::actingAs($owner);

        // Schedule 1: due today -> picked up by artisan collectng:run-recurring --sync
        $today = now()->toDateString();
        $dueScheduleId = $this->postJson('/api/recurring-invoices', $this->schedulePayload($customer, [
            'title' => 'Due Today Weekly',
            'frequency' => 'weekly',
            'start_date' => $today,
            'auto_send_email' => true,
        ]))->assertStatus(201)->json('recurring_invoice.id');

        // Schedule 2: starts in 10 days -> NOT picked up by run-recurring, triggered via generate-now
        $futureDate = now()->addDays(10)->toDateString();
        $futureScheduleId = $this->postJson('/api/recurring-invoices', $this->schedulePayload($customer, [
            'title' => 'Future Monthly Retainer',
            'frequency' => 'monthly',
            'start_date' => $futureDate,
            'auto_send_email' => true,
        ]))->assertStatus(201)->json('recurring_invoice.id');

        $this->artisan('collectng:run-recurring --sync')
            ->assertExitCode(0);

        $dueSchedule = RecurringInvoice::where('uuid', $dueScheduleId)->firstOrFail();
        $this->assertSame(1, $dueSchedule->generated_count);
        $this->assertSame(now()->addWeek()->toDateString(), Carbon::parse($dueSchedule->next_billing_date)->toDateString());

        $generatedInv1 = Invoice::where('recurring_invoice_id', $dueSchedule->id)->first();
        $this->assertNotNull($generatedInv1);
        $this->assertSame(Invoice::STATUS_SENT, $generatedInv1->status);
        $this->assertSame($today, $generatedInv1->issue_date->toDateString());

        Mail::assertSent(InvoiceEmailMail::class, function (InvoiceEmailMail $mail) use ($customer, $generatedInv1) {
            return $mail->hasTo($customer->email)
                && str_contains($mail->emailSubject, $generatedInv1->invoice_number)
                && count($mail->attachments()) === 1;
        });

        $this->assertDatabaseHas('chaser_logs', [
            'business_id' => $business->id,
            'invoice_id' => $generatedInv1->id,
            'channel' => 'email',
            'event_type' => 'invoice_delivery',
            'status' => ChaserLog::STATUS_SENT,
        ]);

        $this->assertTrue(
            AuditLog::where('business_id', $business->id)
                ->where('action', 'recurring_invoice.generated')
                ->where('subject_id', $generatedInv1->id)
                ->exists()
        );

        // Future schedule was NOT generated by run-recurring
        $futureScheduleModel = RecurringInvoice::where('uuid', $futureScheduleId)->firstOrFail();
        $this->assertSame(0, $futureScheduleModel->generated_count);

        // Trigger future schedule via POST /api/recurring-invoices/{id}/generate-now
        $genNowRes = $this->postJson("/api/recurring-invoices/{$futureScheduleId}/generate-now")
            ->assertStatus(201);

        $genInv2Id = $genNowRes->json('invoice.id');
        $expectedNextFuture = Carbon::parse($futureDate)->addMonthNoOverflow()->toDateString();

        $genNowRes->assertJsonPath('invoice.recurring_invoice_id', $futureScheduleModel->id)
            ->assertJsonPath('recurring_invoice.generated_count', 1)
            ->assertJsonPath('recurring_invoice.next_billing_date', $expectedNextFuture);

        $this->assertDatabaseHas('chaser_logs', [
            'business_id' => $business->id,
            'invoice_id' => Invoice::where('uuid', $genInv2Id)->value('id'),
            'event_type' => 'invoice_delivery',
        ]);

        $this->getJson("/api/recurring-invoices/{$futureScheduleId}/history")
            ->assertOk()
            ->assertJsonCount(1, 'invoices')
            ->assertJsonPath('invoices.0.id', $genInv2Id);
    }

    public function test_idempotency_prevents_duplicate_invoices_for_same_billing_period(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        [$owner, , $customer] = $this->setupWorkspace('growth');
        $billingDate = now()->toDateString();

        $schedule = RecurringInvoice::create([
            'business_id' => $customer->business_id,
            'customer_id' => $customer->id,
            'created_by' => $owner->id,
            'title' => 'Idempotent Retainer',
            'frequency' => 'monthly',
            'start_date' => $billingDate,
            'next_billing_date' => $billingDate,
            'due_days' => 14,
            'status' => RecurringInvoice::STATUS_ACTIVE,
            'auto_send_email' => true,
            'items' => [
                ['description' => 'Retainer Fee', 'quantity' => 1, 'unit_price_kobo' => 100_000_00],
            ],
        ]);

        $service = app(RecurringInvoiceService::class);
        $firstInvoice = $service->generateNextInvoice($schedule, $owner, 'http://localhost:5173');
        $this->assertNotNull($firstInvoice);

        // Simulate stale next_billing_date replay for the exact same period
        $schedule->refresh();
        $schedule->update(['next_billing_date' => $billingDate]);

        $replayedInvoice = $service->generateNextInvoice($schedule->fresh(), $owner, 'http://localhost:5173');
        $this->assertSame($firstInvoice->id, $replayedInvoice?->id);

        (new GenerateRecurringInvoiceJob($schedule->id, 'http://localhost:5173'))->handle($service);

        $this->assertSame(1, Invoice::where('recurring_invoice_id', $schedule->id)->count());
        Mail::assertSentCount(1);
    }

    public function test_pause_resume_cancel_end_date_completion_and_tenant_isolation(): void
    {
        Mail::fake();
        [$ownerA, $businessA, $customerA] = $this->setupWorkspace('growth', 'Alpha Services');
        [$ownerB] = $this->setupWorkspace('growth', 'Beta Services');

        Sanctum::actingAs($ownerA);

        // Schedule with end_date allowing exactly 2 weekly cycles (2026-11-01 and 2026-11-08, end_date 2026-11-10)
        $schedRes = $this->postJson('/api/recurring-invoices', $this->schedulePayload($customerA, [
            'title' => 'Bounded Weekly Project',
            'frequency' => 'weekly',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-10',
            'auto_send_email' => false,
        ]))->assertStatus(201);

        $schedId = $schedRes->json('recurring_invoice.id');

        // Pause -> status=paused, cannot generate-now
        $this->postJson("/api/recurring-invoices/{$schedId}/pause")
            ->assertOk()
            ->assertJsonPath('recurring_invoice.status', RecurringInvoice::STATUS_PAUSED);

        $this->postJson("/api/recurring-invoices/{$schedId}/generate-now")->assertStatus(422);

        // Resume -> status=active
        $this->postJson("/api/recurring-invoices/{$schedId}/resume")
            ->assertOk()
            ->assertJsonPath('recurring_invoice.status', RecurringInvoice::STATUS_ACTIVE);

        // Cycle 1 (2026-11-01) -> next_billing_date becomes 2026-11-08 (<= end_date 2026-11-10), stays active
        $this->postJson("/api/recurring-invoices/{$schedId}/generate-now")
            ->assertStatus(201)
            ->assertJsonPath('recurring_invoice.status', RecurringInvoice::STATUS_ACTIVE)
            ->assertJsonPath('recurring_invoice.next_billing_date', '2026-11-08');

        // Cycle 2 (2026-11-08) -> next would be 2026-11-15 (> end_date 2026-11-10), marks status=completed
        $this->postJson("/api/recurring-invoices/{$schedId}/generate-now")
            ->assertStatus(201)
            ->assertJsonPath('recurring_invoice.status', RecurringInvoice::STATUS_COMPLETED)
            ->assertJsonPath('recurring_invoice.generated_count', 2);

        // Completed schedule cannot generate-now, edit, or cancel
        $this->postJson("/api/recurring-invoices/{$schedId}/generate-now")->assertStatus(422);
        $this->putJson("/api/recurring-invoices/{$schedId}", ['title' => 'Edit Completed'])->assertStatus(422);
        $this->postJson("/api/recurring-invoices/{$schedId}/cancel")->assertStatus(422);

        // Second schedule cancelled explicitly
        $cancelSchedId = $this->postJson('/api/recurring-invoices', $this->schedulePayload($customerA, [
            'title' => 'Cancellable Retainer',
            'auto_send_email' => false,
        ]))->assertStatus(201)->json('recurring_invoice.id');

        $this->postJson("/api/recurring-invoices/{$cancelSchedId}/cancel")
            ->assertOk()
            ->assertJsonPath('recurring_invoice.status', RecurringInvoice::STATUS_CANCELLED);

        $this->putJson("/api/recurring-invoices/{$cancelSchedId}", ['title' => 'After Cancel'])->assertStatus(422);

        // Cross-tenant isolation:
        // 1) Accessing Business A's schedule ID from Tenant B's workspace returns 404 Not Found
        // 2) Using X-Organization-Id targeting Business A returns 403 Forbidden
        Sanctum::actingAs($ownerB);
        $this->getJson("/api/recurring-invoices/{$cancelSchedId}")->assertNotFound();
        $this->postJson("/api/recurring-invoices/{$cancelSchedId}/pause")->assertNotFound();
        $this->postJson("/api/recurring-invoices/{$cancelSchedId}/resume")->assertNotFound();
        $this->postJson("/api/recurring-invoices/{$cancelSchedId}/cancel")->assertNotFound();
        $this->postJson("/api/recurring-invoices/{$cancelSchedId}/generate-now")->assertNotFound();
        $this->getJson("/api/recurring-invoices/{$cancelSchedId}/history")->assertNotFound();

        $this->withHeaders(['X-Organization-Id' => (string) $businessA->id])
            ->getJson('/api/recurring-invoices')
            ->assertForbidden();
        $this->withHeaders(['X-Organization-Id' => (string) $businessA->id])
            ->postJson("/api/recurring-invoices/{$cancelSchedId}/pause")
            ->assertForbidden();
    }
}
