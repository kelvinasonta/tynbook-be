<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Notifications\Models\ChaserLog;
use Tests\TestCase;

class ScheduledInvoiceDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function registerOwnerAndCustomer(): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Chidi Obi',
            'email' => 'owner-sched@tynbook.ng',
            'password' => 'secret1234',
            'business_name' => 'Chidi Logistics Ltd',
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        Sanctum::actingAs($user);

        $custRes = $this->postJson('/api/customers', [
            'name' => 'Bola Tinubu-Client',
            'company_name' => 'Lagos Freight Co',
            'email' => 'billing@lagosfreight.ng',
            'phone' => '+2348012345678',
            'payment_terms_days' => 14,
        ])->assertCreated();

        return [$user, $custRes->json('customer.id')];
    }

    public function test_scheduled_invoice_is_issued_and_emailed_when_due(): void
    {
        Mail::fake();
        [, $customerId] = $this->registerOwnerAndCustomer();

        $scheduledAt = Carbon::now('UTC')->addHours(2)->startOfMinute();

        $createRes = $this->postJson('/api/invoices', [
            'customer_id' => $customerId,
            'document_type' => 'invoice',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => false,
            'scheduled_send_at' => $scheduledAt->toIso8601String(),
            'send_channels' => ['email'],
            'items' => [
                [
                    'description' => 'Express Lagos-Abuja Haulage',
                    'quantity' => 2,
                    'unit_price_kobo' => 5000000,
                    'tax_treatment' => 'taxable',
                ],
            ],
        ])->assertCreated();

        $invoiceUuid = $createRes->json('invoice.id');
        $invoice = Invoice::where('uuid', $invoiceUuid)->firstOrFail();

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->status);
        $this->assertNotNull($invoice->scheduled_send_at);

        // Before scheduled time -> should not dispatch
        $this->artisan('tynbook:dispatch-scheduled-invoices')->assertExitCode(0);
        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->status);
        Mail::assertNothingSent();

        // Advance past scheduled time -> should issue, email PDF, log ChaserLog, and clear scheduled_send_at
        $this->travel(3)->hours();
        $this->artisan('tynbook:dispatch-scheduled-invoices')->assertExitCode(0);

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_SENT, $invoice->status);
        $this->assertNotNull($invoice->sent_at);
        $this->assertNull($invoice->scheduled_send_at);

        Mail::assertSent(InvoiceEmailMail::class, function (InvoiceEmailMail $mail): bool {
            return $mail->hasTo('billing@lagosfreight.ng');
        });

        $this->assertDatabaseHas('chaser_logs', [
            'invoice_id' => $invoice->id,
            'channel' => 'email',
            'event_type' => 'invoice_delivery',
            'recipient' => 'billing@lagosfreight.ng',
            'status' => ChaserLog::STATUS_SENT,
        ]);
    }

    public function test_schedule_endpoint_reschedules_cancels_and_rejects_sent_invoices(): void
    {
        Mail::fake();
        [, $customerId] = $this->registerOwnerAndCustomer();

        $createRes = $this->postJson('/api/invoices', [
            'customer_id' => $customerId,
            'document_type' => 'invoice',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => false,
            'items' => [
                [
                    'description' => 'Warehouse Storage',
                    'quantity' => 1,
                    'unit_price_kobo' => 2500000,
                    'tax_treatment' => 'taxable',
                ],
            ],
        ])->assertCreated();

        $invoiceUuid = $createRes->json('invoice.id');
        $newTime = Carbon::now('UTC')->addDay()->startOfMinute();

        // Schedule draft invoice
        $this->patchJson("/api/invoices/{$invoiceUuid}/schedule", [
            'scheduled_send_at' => $newTime->toIso8601String(),
        ])->assertOk();

        $invoice = Invoice::where('uuid', $invoiceUuid)->firstOrFail();
        $this->assertNotNull($invoice->scheduled_send_at);
        $this->assertTrue($invoice->scheduled_send_at->equalTo($newTime));

        // Cancel schedule
        $this->patchJson("/api/invoices/{$invoiceUuid}/schedule", [
            'scheduled_send_at' => null,
        ])->assertOk();

        $invoice->refresh();
        $this->assertNull($invoice->scheduled_send_at);

        // Send invoice manually -> scheduling afterwards must fail with 422
        $this->postJson("/api/invoices/{$invoiceUuid}/send", [])->assertOk();

        $this->patchJson("/api/invoices/{$invoiceUuid}/schedule", [
            'scheduled_send_at' => $newTime->toIso8601String(),
        ])->assertStatus(422);
    }

    public function test_terminal_business_rule_failure_clears_schedule_to_prevent_infinite_retries(): void
    {
        Mail::fake();
        [, $customerId] = $this->registerOwnerAndCustomer();

        $createRes = $this->postJson('/api/invoices', [
            'customer_id' => $customerId,
            'document_type' => 'invoice',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => false,
            'scheduled_send_at' => Carbon::now('UTC')->addHour()->toIso8601String(),
            'items' => [
                [
                    'description' => 'Fleet Lease',
                    'quantity' => 1,
                    'unit_price_kobo' => 1000000,
                    'tax_treatment' => 'taxable',
                ],
            ],
        ])->assertCreated();

        $invoice = Invoice::where('uuid', $createRes->json('invoice.id'))->firstOrFail();
        $invoice->update(['credit_approval_status' => Invoice::CREDIT_REJECTED]);

        $this->travel(2)->hours();
        $this->artisan('tynbook:dispatch-scheduled-invoices')->assertExitCode(0);

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->status);
        $this->assertNull($invoice->scheduled_send_at);
        Mail::assertNothingSent();
    }
}
