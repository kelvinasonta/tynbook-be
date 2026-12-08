<?php

namespace Tests\Feature;

use Modules\Notifications\Mail\ReceiptEmailMail;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptAndConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(string $name = 'Horizon Supplies Nigeria Ltd'): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'email' => 'finance@horizon.ng',
            'phone' => '+2348099988877',
            'address' => '22 Marina Street, Lagos',
            'bank_name' => 'Access Bank',
            'account_number' => '0011223344',
            'account_name' => $name,
            'default_vat_rate' => 0,
            'default_wht_rate' => 0,
            'paystack_secret_key' => 'sk_test_horizon_secret_123',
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
            'name' => 'Chinedu Obi',
            'company_name' => 'Vanguard Retail Ltd',
            'email' => 'accounts@vanguardretail.ng',
            'phone' => '08035556677',
            'address' => '15 Awolowo Road, Ikoyi',
            'tin' => '10099887-0001',
        ]);

        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'mark_sent' => true,
            'items' => [
                ['description' => 'Bulk Industrial Packaging', 'quantity' => 10, 'unit_price_kobo' => 100_000_00],
            ],
        ], $owner);

        return [$owner, $business, $customer, $invoice];
    }

    public function test_unverified_or_rejected_payments_never_generate_receipts(): void
    {
        Mail::fake();
        [$owner, $business, , $invoice] = $this->setupWorkspace();

        // Client submits unverified bank transfer proof via public link
        $proofRes = $this->postJson("/api/public/invoices/{$invoice->public_token}/transfer-proof", [
            'amount_kobo' => 400_000_00,
            'payer_name' => 'Vanguard Retail Ltd',
            'reference' => 'NIP-UNVERIFIED-1',
        ])->assertStatus(201);

        $paymentId = $proofRes->json('payment.id');
        $this->assertSame(0, Receipt::where('business_id', $business->id)->count());

        Sanctum::actingAs($owner);
        // Attempting to download receipt PDF for unverified payment must be blocked (422)
        $this->get("/api/payments/{$paymentId}/receipt/pdf")->assertStatus(422);

        // Rejecting the transfer leaves zero receipts issued and sends no receipt mail
        $this->postJson("/api/payments/{$paymentId}/verify", ['approve' => false])
            ->assertOk()
            ->assertJsonPath('receipt', null);

        $this->assertSame(0, Receipt::where('business_id', $business->id)->count());
        Mail::assertNothingSent();
    }

    public function test_partial_and_multiple_verified_payments_issue_sequential_receipts_and_thank_you_confirmations(): void
    {
        Mail::fake();
        Storage::fake('public');
        [$owner, $business, , $invoice] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        // Pending transfer #1 (partial ₦400,000 of ₦1,000,000)
        $pendingId = $this->postJson("/api/public/invoices/{$invoice->public_token}/transfer-proof", [
            'amount_kobo' => 400_000_00,
            'payer_name' => 'Vanguard Retail Ltd',
            'reference' => 'NIP-PART-1',
        ])->assertStatus(201)->json('payment.id');

        // Verify partial payment #1 -> auto-issues RCT-YYYY-0001 + sends thank-you confirmation email with PDF
        $verifyRes = $this->postJson("/api/payments/{$pendingId}/verify", ['approve' => true])
            ->assertOk();

        $r1Id = $verifyRes->json('receipt.id');
        $r1Number = $verifyRes->json('receipt.receipt_number');
        $r1Token = $verifyRes->json('receipt.public_token');

        $this->assertStringStartsWith('RCT-', $r1Number);
        $verifyRes->assertJsonPath('receipt.amount_paid_kobo', 400_000_00)
            ->assertJsonPath('receipt.invoice_total_kobo', 1_000_000_00)
            ->assertJsonPath('receipt.invoice_paid_to_date_kobo', 400_000_00)
            ->assertJsonPath('receipt.outstanding_balance_kobo', 600_000_00)
            ->assertJsonPath('confirmations.email.sent', true);

        Mail::assertSent(ReceiptEmailMail::class, function (ReceiptEmailMail $mail) use ($r1Number) {
            return $mail->hasTo('accounts@vanguardretail.ng')
                && str_contains($mail->emailSubject, $r1Number)
                && count($mail->attachments()) === 1;
        });

        // Verify payment #2 (remaining ₦600,000 via Paystack webhook) -> auto-issues RCT-YYYY-0002 with 0 balance
        $webhookPayload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK-FINAL-600K',
                'amount' => 600_000_00,
                'customer' => ['email' => 'accounts@vanguardretail.ng'],
                'metadata' => ['invoice_token' => $invoice->public_token],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha512', $webhookPayload, 'sk_test_horizon_secret_123');

        $whRes = $this->call(
            'POST',
            '/api/webhooks/paystack',
            [],
            [],
            [],
            ['HTTP_X-Paystack-Signature' => $sig, 'CONTENT_TYPE' => 'application/json'],
            $webhookPayload
        )->assertOk();

        $r2Id = $whRes->json('receipt_id');
        $r2Number = $whRes->json('receipt_number');
        $this->assertNotSame($r1Number, $r2Number);

        $r2 = Receipt::findOrFail($r2Id);
        $this->assertSame(600_000_00, $r2->amount_paid_kobo);
        $this->assertSame(1_000_000_00, $r2->invoice_paid_to_date_kobo);
        $this->assertSame(0, $r2->outstanding_balance_kobo);

        // Receipt listing shows both issued receipts scoped to this business
        $this->getJson('/api/receipts')
            ->assertOk()
            ->assertJsonCount(2, 'receipts');

        // Public receipt endpoint & PDF download work securely without auth
        $this->getJson("/api/public/receipts/{$r1Token}")
            ->assertOk()
            ->assertJsonPath('receipt.receipt_number', $r1Number)
            ->assertJsonPath('receipt.outstanding_balance_kobo', 600_000_00);

        $publicPdf = $this->get("/api/public/receipts/{$r1Token}/pdf");
        $publicPdf->assertOk();
        $this->assertSame('application/pdf', $publicPdf->headers->get('Content-Type'));
    }

    public function test_receipt_template_selection_whatsapp_sms_dispatch_link_rotation_and_tenant_isolation(): void
    {
        Mail::fake();
        config([
            'services.whatsapp.token' => 'wa_live_token',
            'services.whatsapp.phone_number_id' => '1234567890',
            'services.termii.api_key' => 'termii_live_key',
            'services.termii.sender_id' => 'HorizonNG',
        ]);
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test.123']]], 200),
            'https://api.ng.termii.com/*' => Http::response(['message_id' => 'termii.test.456'], 200),
        ]);

        [$ownerA, $businessA, , $invoiceA] = $this->setupWorkspace('Horizon Supplies Nigeria Ltd');
        [$ownerB] = $this->setupWorkspace('Other Tenant Corp');

        Sanctum::actingAs($ownerA);
        $payRes = $this->postJson("/api/invoices/{$invoiceA->uuid}/payments", [
            'amount_kobo' => 500_000_00,
            'method' => 'bank_transfer',
            'reference' => 'GTB-887766',
        ])->assertStatus(201);

        $receiptId = $payRes->json('receipt.id');
        $oldToken = $payRes->json('receipt.public_token');

        // Select a custom receipt template
        $customTpl = DocumentTemplate::create([
            'business_id' => $businessA->id,
            'name' => 'Executive Receipt Template',
            'type' => DocumentTemplate::TYPE_RECEIPT,
            'style' => 'corporate',
            'is_default' => false,
            'primary_color' => '#1B212D',
            'accent_color' => '#C8EE44',
        ]);

        $this->patchJson("/api/receipts/{$receiptId}/template", ['template_id' => $customTpl->id])
            ->assertOk()
            ->assertJsonPath('receipt.template_id', $customTpl->id);

        // Authenticated printable PDF succeeds
        $pdfRes = $this->get("/api/receipts/{$receiptId}/pdf");
        $pdfRes->assertOk();
        $this->assertSame('application/pdf', $pdfRes->headers->get('Content-Type'));

        // Dispatch confirmation explicitly across Email, WhatsApp, and SMS
        $sendRes = $this->postJson("/api/receipts/{$receiptId}/send", [
            'channels' => ['email', 'whatsapp', 'sms'],
        ])->assertOk();

        $sendRes->assertJsonPath('results.email.sent', true)
            ->assertJsonPath('results.whatsapp.status', ChaserLog::STATUS_SENT)
            ->assertJsonPath('results.sms.status', ChaserLog::STATUS_SENT);

        Http::assertSentCount(4); // 2 during auto-confirm on store() + 2 during explicit send()

        // Rotate share link invalidates old token
        $rotateRes = $this->postJson("/api/receipts/{$receiptId}/regenerate-link")->assertOk();
        $newToken = $rotateRes->json('receipt.public_token');
        $this->assertNotSame($oldToken, $newToken);
        $this->getJson("/api/public/receipts/{$oldToken}")->assertNotFound();
        $this->getJson("/api/public/receipts/{$newToken}")->assertOk();

        // Cross-tenant isolation: Tenant B cannot access Tenant A's receipt
        Sanctum::actingAs($ownerB);
        $this->getJson("/api/receipts/{$receiptId}")->assertNotFound();
        $this->get("/api/receipts/{$receiptId}/pdf")->assertNotFound();
    }
}
