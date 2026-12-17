<?php

namespace Tests\Feature;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class DataExportOwnershipAndAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_csv_zip_and_full_organization_exports_work_without_lock_in(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Kemi Owner',
            'email' => 'kemi@portable.ng',
            'password' => 'password123',
            'business_name' => 'Portable Ventures Ltd',
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
        ])->assertCreated();

        $owner = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $owner->markEmailAsVerified();
        $business = Business::where('uuid', $reg->json('business.id'))->firstOrFail();
        Sanctum::actingAs($owner);

        // Seed customer (with formula-like name to test CSV sanitization), invoice, payment, expense, document
        $cust = $this->postJson('/api/customers', [
            'name' => '=SUM(1+1) Client',
            'company_name' => 'Apex Retail Ltd',
            'email' => 'apex@retail.ng',
            'phone' => '08031234567',
        ])->assertCreated();
        $custId = $cust->json('customer.id');

        $inv = $this->postJson('/api/invoices', [
            'customer_id' => $custId,
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-08',
            'vat_rate' => 7.5,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Consulting', 'quantity' => 1, 'unit_price_kobo' => 100_000_00],
            ],
        ])->assertCreated();
        $invId = $inv->json('invoice.id');

        $this->postJson("/api/invoices/{$invId}/payments", [
            'amount_kobo' => (int) $inv->json('invoice.net_payable_kobo'),
            'method' => 'bank_transfer',
            'reference' => 'TRX-PORT-1',
        ])->assertCreated();

        $this->postJson('/api/finance/expenses', [
            'title' => 'Lagos Fiber Internet',
            'category' => 'utilities',
            'vendor_name' => 'FiberOne',
            'amount_kobo' => 25_000_00,
            'expense_date' => '2026-11-24',
        ])->assertCreated();

        $docFile = UploadedFile::fake()->createWithContent('tax-clearance.txt', 'FIRS Clearance Certificate 2026');
        $this->post('/api/documents', [
            'file' => $docFile,
            'title' => 'Tax Clearance 2026',
            'folder' => 'compliance',
        ])->assertCreated();

        // 1. Customers CSV (formula cell escaped)
        $custCsv = $this->get('/api/exports/customers.csv')->assertOk();
        $custContent = $custCsv->streamedContent();
        $this->assertStringContainsString("'=SUM(1+1) Client", $custContent);

        // 2. Invoices CSV
        $invCsv = $this->get('/api/exports/invoices.csv')->assertOk();
        $this->assertStringContainsString($inv->json('invoice.invoice_number'), $invCsv->streamedContent());

        // 3. Transactions CSV
        $txCsv = $this->get('/api/exports/transactions.csv')->assertOk();
        $this->assertStringContainsString('TRX-PORT-1', $txCsv->streamedContent());

        // 4. Expenses CSV
        $expCsv = $this->get('/api/exports/expenses.csv')->assertOk();
        $this->assertStringContainsString('Lagos Fiber Internet', $expCsv->streamedContent());

        // 5. Financial Report CSV
        $finCsv = $this->get('/api/exports/financial-report.csv')->assertOk();
        $finContent = $finCsv->streamedContent();
        $this->assertStringContainsString('Net Operating Cashflow', $finContent);
        $this->assertStringContainsString('Approved & Paid Expenses', $finContent);

        // 6. Company Documents ZIP
        $docsZipRes = $this->get('/api/exports/documents.zip')->assertOk();
        $docsZipPath = $docsZipRes->getFile()->getPathname();
        $zip1 = new ZipArchive();
        $this->assertTrue($zip1->open($docsZipPath) === true);
        $this->assertNotFalse($zip1->locateName('documents_manifest.csv'));
        $this->assertNotFalse($zip1->locateName('documents/compliance/1_tax-clearance.txt'));
        $zip1->close();

        // 7. Full Organization Portability ZIP
        $fullZipRes = $this->get('/api/exports/full-archive.zip')->assertOk();
        $fullZipPath = $fullZipRes->getFile()->getPathname();
        $zip2 = new ZipArchive();
        $this->assertTrue($zip2->open($fullZipPath) === true);
        foreach ([
            'README.txt',
            'organization.json',
            'csv/customers.csv',
            'csv/invoices.csv',
            'csv/transactions.csv',
            'csv/receipts.csv',
            'csv/expenses.csv',
            'csv/financial_statement.csv',
            'csv/audit_logs.csv',
            'tenant_data/isolated_tables.json',
            'documents/compliance/1_tax-clearance.txt',
        ] as $expectedEntry) {
            $this->assertNotFalse($zip2->locateName($expectedEntry), "Missing {$expectedEntry} in full export ZIP.");
        }
        $orgJson = json_decode((string) $zip2->getFromName('organization.json'), true);
        $this->assertArrayNotHasKey('paystack_secret_key', $orgJson['organization']);
        $zip2->close();
    }

    public function test_audit_logs_record_who_changed_invoice_payment_permissions_customer_and_bank(): void
    {
        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Bola Owner',
            'email' => 'bola@auditco.ng',
            'password' => 'password123',
            'business_name' => 'AuditCo Nigeria Ltd',
        ])->assertCreated();

        $owner = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $owner->markEmailAsVerified();
        $business = Business::where('uuid', $reg->json('business.id'))->firstOrFail();
        $owner->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();
        $business->forceFill([
            'plan' => 'growth',
            'subscription_status' => 'active',
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
        ])->save();

        Sanctum::actingAs($owner);

        // Invite an accountant & change their permissions + role
        $this->postJson('/api/team/invite', [
            'name' => 'Emeka Accountant',
            'email' => 'emeka@auditco.ng',
            'role' => 'staff',
        ])->assertCreated();
        $staff = User::where('email', 'emeka@auditco.ng')->firstOrFail();

        $this->patchJson("/api/team/{$staff->uuid}/role", ['role' => 'finance'])->assertOk();
        $this->putJson("/api/team/{$staff->uuid}/permissions", [
            'grant' => ['invoices.edit'],
            'revoke' => [],
        ])->assertOk();

        // Change company bank details
        $this->putJson("/api/organizations/{$business->uuid}", [
            'name' => 'AuditCo Nigeria Ltd',
            'bank_name' => 'Zenith Bank',
            'account_number' => '1019998887',
            'account_name' => 'AuditCo Nigeria Ltd',
            'default_vat_rate' => 7.5,
            'default_wht_rate' => 0,
            'invoice_prefix' => 'INV',
        ])->assertOk();

        // Create & delete a customer
        $tempCust = $this->postJson('/api/customers', [
            'name' => 'Disposable Lead',
            'phone' => '08030001122',
        ])->assertCreated();
        $this->deleteJson('/api/customers/'.$tempCust->json('customer.id'))->assertOk();

        // Create customer + invoice, change invoice, submit transfer proof, approve payment
        $cust = $this->postJson('/api/customers', [
            'name' => 'Active Client',
            'phone' => '08039990000',
        ])->assertCreated();

        $inv = $this->postJson('/api/invoices', [
            'customer_id' => $cust->json('customer.id'),
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-01',
            'mark_sent' => true,
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price_kobo' => 50_000_00]],
        ])->assertCreated();

        $invId = $inv->json('invoice.id');
        $this->putJson("/api/invoices/{$invId}", [
            'due_date' => '2026-12-15',
            'lpo_number' => 'LPO-2026-88',
        ])->assertOk();

        $pubToken = $inv->json('invoice.public_token');
        $proofRes = $this->postJson("/api/public/invoices/{$pubToken}/transfer-proof", [
            'amount_kobo' => (int) $inv->json('invoice.net_payable_kobo'),
            'payer_name' => 'Active Client Ltd',
            'reference' => 'BANK-PROOF-77',
        ])->assertCreated();

        $paymentId = $proofRes->json('payment.id');
        Sanctum::actingAs($owner);
        $this->postJson("/api/payments/{$paymentId}/verify", ['approve' => true])->assertOk();

        // Verify all 5 required audit trail events + structured diffs exist via /api/audit-logs
        $logsRes = $this->getJson('/api/audit-logs?per_page=100')->assertOk();
        $actions = collect($logsRes->json('audit_logs'))->pluck('action')->all();

        $this->assertContains('invoice.updated', $actions);
        $this->assertContains('payment.verified', $actions);
        $this->assertContains('team.role_updated', $actions);
        $this->assertContains('team.member_permissions_updated', $actions);
        $this->assertContains('customer.deleted', $actions);
        $this->assertContains('organization.bank_details_updated', $actions);

        $bankLog = AuditLog::where('business_id', $business->id)
            ->where('action', 'organization.bank_details_updated')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('GTBank', $bankLog->metadata['changes']['bank_name']['from']);
        $this->assertSame('Zenith Bank', $bankLog->metadata['changes']['bank_name']['to']);
        $this->assertSame('0123456789', $bankLog->metadata['changes']['account_number']['from']);
        $this->assertSame('1019998887', $bankLog->metadata['changes']['account_number']['to']);

        $invLog = AuditLog::where('business_id', $business->id)
            ->where('action', 'invoice.updated')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('LPO-2026-88', $invLog->metadata['changes']['lpo_number']['to']);

        $auditCsv = $this->get('/api/audit-logs/export.csv')->assertOk();
        $this->assertStringContainsString('organization.bank_details_updated', $auditCsv->streamedContent());
    }

    public function test_retention_closure_grace_and_permanent_deletion_lifecycle(): void
    {
        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Chidi Owner',
            'email' => 'chidi@close.ng',
            'password' => 'password123',
            'business_name' => 'CloseSafe Enterprises',
        ])->assertCreated();

        $owner = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $owner->markEmailAsVerified();
        $business = Business::where('uuid', $reg->json('business.id'))->firstOrFail();
        $businessId = $business->id;
        Sanctum::actingAs($owner);

        $this->getJson('/api/ownership')
            ->assertOk()
            ->assertJsonPath('organization.audit_retention_days', 2555)
            ->assertJsonPath('policy.closure_grace_days', 30);

        // Update retention policy
        $this->putJson('/api/ownership/retention', ['audit_retention_days' => 1095])
            ->assertOk()
            ->assertJsonPath('audit_retention_days', 1095);

        // Request 30-day closure (wrong confirmation fails)
        $this->postJson('/api/ownership/closure/request', [
            'confirm_business_name' => 'Wrong Name',
        ])->assertStatus(422);

        $this->postJson('/api/ownership/closure/request', [
            'confirm_business_name' => 'CloseSafe Enterprises',
            'reason' => 'Consolidating entities',
        ])->assertOk()->assertJsonPath('business.status', 'pending_closure');

        // Still allowed to export & cancel during 30-day grace
        $this->get('/api/exports/customers.csv')->assertOk();

        $this->postJson('/api/ownership/closure/cancel')
            ->assertOk()
            ->assertJsonPath('business.status', 'active');

        // Permanent purge drops central + tenant records cleanly
        $this->deleteJson('/api/ownership/closure/purge', [
            'confirm_business_name' => 'CloseSafe Enterprises',
            'export_acknowledged' => true,
        ])->assertOk()->assertJsonPath('deleted_business_id', $businessId);

        $this->assertDatabaseMissing('businesses', ['id' => $businessId]);
    }
}
