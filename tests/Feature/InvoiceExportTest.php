<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\ExportJob;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class InvoiceExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_export_supports_csv_and_xlsx_with_all_columns(): void
    {
        $user = User::factory()->create(['plan' => 'business']);
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Invoice Export Ltd',
            'email' => 'owner@invexport.ng',
            'phone' => '08055554444',
            'plan' => 'business',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Acme Buyer',
            'company_name' => 'Acme Logistics Ltd',
            'email' => 'billing@acmelogistics.ng',
            'tin' => 'TIN-998877',
            'phone' => '08011112222',
        ]);

        Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-001',
            'public_token' => 'tok-inv-exp-1',
            'status' => Invoice::STATUS_SENT,
            'issue_date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'lpo_number' => 'LPO-42',
            'subtotal_kobo' => 1000000,
            'vat_kobo' => 75000,
            'total_kobo' => 1075000,
            'net_payable_kobo' => 1075000,
            'paid_kobo' => 0,
        ]);

        Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-002',
            'public_token' => 'tok-inv-exp-2',
            'status' => Invoice::STATUS_PAID,
            'issue_date' => '2026-12-02',
            'due_date' => '2026-12-16',
            'subtotal_kobo' => 500000,
            'vat_kobo' => 0,
            'total_kobo' => 500000,
            'net_payable_kobo' => 500000,
            'paid_kobo' => 500000,
        ]);

        Sanctum::actingAs($user);

        $csvAll = $this->get('/api/invoices/export?format=csv&status=all');
        $csvAll->assertOk();
        $csvContent = $csvAll->streamedContent();
        $this->assertStringContainsString('Invoice Number', $csvContent);
        $this->assertStringContainsString('Customer Email', $csvContent);
        $this->assertStringContainsString('LPO Number', $csvContent);
        $this->assertStringContainsString('INV-2026-001', $csvContent);
        $this->assertStringContainsString('INV-2026-002', $csvContent);
        $this->assertStringContainsString('LPO-42', $csvContent);

        $csvSent = $this->get('/api/invoices/export?format=csv&status=sent');
        $csvSent->assertOk();
        $sentContent = $csvSent->streamedContent();
        $this->assertStringContainsString('INV-2026-001', $sentContent);
        $this->assertStringNotContainsString('INV-2026-002', $sentContent);

        $xlsx = $this->get('/api/invoices/export?format=xlsx&status=all');
        $xlsx->assertOk();
        $xlsx->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_large_export_queues_job_notifies_user_and_can_be_downloaded(): void
    {
        Storage::fake('local');
        config(['exports.sync_threshold' => 1]);

        $user = User::factory()->create(['plan' => 'enterprise']);
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Queued Export Ltd',
            'email' => 'owner@queued.ng',
            'phone' => '08055553333',
            'plan' => 'enterprise',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Bulk Buyer',
            'phone' => '08033334444',
        ]);

        foreach (['INV-Q-1', 'INV-Q-2'] as $idx => $num) {
            Invoice::forceCreate([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'document_type' => Invoice::DOC_INVOICE,
                'invoice_number' => $num,
                'public_token' => 'tok-q-'.$idx,
                'status' => Invoice::STATUS_SENT,
                'issue_date' => '2026-12-01',
                'due_date' => '2026-12-15',
                'subtotal_kobo' => 100000,
                'vat_kobo' => 0,
                'total_kobo' => 100000,
                'net_payable_kobo' => 100000,
                'paid_kobo' => 0,
            ]);
        }

        Sanctum::actingAs($user);

        $queuedRes = $this->getJson('/api/invoices/export?format=xlsx&status=all');
        $queuedRes->assertStatus(202)
            ->assertJson(['queued' => true]);

        $job = ExportJob::where('business_id', $business->id)->firstOrFail();
        $this->assertSame(ExportJob::STATUS_READY, $job->status);
        $this->assertSame(2, $job->row_count);
        Storage::disk('local')->assertExists($job->file_path);

        $this->getJson('/api/exports/jobs')
            ->assertOk()
            ->assertJsonFragment(['id' => $job->uuid, 'status' => 'ready']);

        $download = $this->get("/api/exports/jobs/{$job->uuid}/download");
        $download->assertOk();
        $download->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_can_inspect_and_import_invoices_from_csv(): void
    {
        $user = User::factory()->create(['plan' => 'business']);
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Import Inv Ltd',
            'email' => 'owner@impinv.ng',
            'phone' => '08055551111',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        Sanctum::actingAs($user);

        $csv = "Invoice No,Client Name,Client Email,Description,Quantity,Amount,Status\nINV-IMP-101,Zara Foods Ltd,zara@foods.ng,Consulting Retainer,2,50000,sent\n";
        $file1 = UploadedFile::fake()->createWithContent('invoices.csv', $csv);

        $this->post('/api/invoices/import/inspect', ['file' => $file1], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['total_rows' => 1]);

        $file2 = UploadedFile::fake()->createWithContent('invoices.csv', $csv);
        $this->post('/api/invoices/import', [
            'file' => $file2,
            'field_map' => json_encode([
                'Invoice No' => 'invoice_number',
                'Client Name' => 'customer_name',
                'Client Email' => 'customer_email',
                'Description' => 'description',
                'Quantity' => 'quantity',
                'Amount' => 'unit_price_ngn',
                'Status' => 'status',
            ]),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['imported_count' => 1, 'skipped_count' => 0]);

        $this->assertDatabaseHas('invoices', [
            'business_id' => $business->id,
            'invoice_number' => 'INV-IMP-101',
            'status' => 'sent',
            'total_kobo' => 10000000,
        ]);

        $importedInvoice = Invoice::where('business_id', $business->id)
            ->where('invoice_number', 'INV-IMP-101')
            ->firstOrFail();

        $this->getJson("/api/invoices/{$importedInvoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.invoice_number', 'INV-IMP-101');
        $this->getJson("/api/invoices/{$importedInvoice->uuid}")
            ->assertOk()
            ->assertJsonPath('invoice.invoice_number', 'INV-IMP-101');
    }
}
