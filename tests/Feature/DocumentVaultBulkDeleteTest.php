<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Documents\Models\CompanyDocument;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class DocumentVaultBulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Zest & Co. Supply Ltd',
            'address' => '14 Admiralty Way, Lekki Phase 1, Lagos',
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
            'account_name' => 'Zest & Co. Supply Ltd',
        ]);
        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->update(['active_business_id' => $business->id]);

        return [$owner, $business];
    }

    public function test_bulk_delete_removes_selected_documents_and_storage_files(): void
    {
        Storage::fake((string) config('filesystems.private_disk', 's3'));
        [$owner] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $doc1 = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('receipt-1.png'),
            'title' => 'Receipt 1',
            'folder' => 'general',
        ])->assertCreated()->json('document');

        $doc2 = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('receipt-2.png'),
            'title' => 'Receipt 2',
            'folder' => 'general',
        ])->assertCreated()->json('document');

        $doc3 = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('receipt-3.png'),
            'title' => 'Receipt 3',
            'folder' => 'contracts',
        ])->assertCreated()->json('document');

        $disk = Storage::disk((string) config('filesystems.private_disk', 's3'));
        $path1 = CompanyDocument::findOrFail($doc1['id'])->storage_path;
        $path2 = CompanyDocument::findOrFail($doc2['id'])->storage_path;
        $path3 = CompanyDocument::findOrFail($doc3['id'])->storage_path;

        $disk->assertExists($path1);
        $disk->assertExists($path2);
        $disk->assertExists($path3);

        $res = $this->postJson('/api/documents/bulk-delete', [
            'ids' => [$doc1['id'], $doc2['id']],
        ]);

        $res->assertOk()->assertJsonPath('deleted_count', 2);

        $this->assertSoftDeleted('company_documents', ['id' => $doc1['id']], 'tenant');
        $this->assertSoftDeleted('company_documents', ['id' => $doc2['id']], 'tenant');
        $this->assertNotSoftDeleted('company_documents', ['id' => $doc3['id']], 'tenant');

        $disk->assertMissing($path1);
        $disk->assertMissing($path2);
        $disk->assertExists($path3);
    }

    public function test_empty_vault_removes_all_documents_and_frees_storage(): void
    {
        Storage::fake((string) config('filesystems.private_disk', 's3'));
        [$owner] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $doc1 = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('img-1.jpg'),
            'title' => 'Image 1',
            'folder' => 'general',
        ])->assertCreated()->json('document');

        $doc2 = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('img-2.jpg'),
            'title' => 'Image 2',
            'folder' => 'invoices',
        ])->assertCreated()->json('document');

        $disk = Storage::disk((string) config('filesystems.private_disk', 's3'));
        $path1 = CompanyDocument::findOrFail($doc1['id'])->storage_path;
        $path2 = CompanyDocument::findOrFail($doc2['id'])->storage_path;

        $this->deleteJson('/api/documents/empty')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirmation']);

        $this->assertSame(2, CompanyDocument::query()->count());

        $res = $this->deleteJson('/api/documents/empty', [
            'confirmation' => 'EMPTY VAULT',
        ]);
        $res->assertOk()->assertJsonPath('deleted_count', 2);

        $this->assertSame(0, CompanyDocument::query()->count());
        $disk->assertMissing($path1);
        $disk->assertMissing($path2);
    }

    public function test_bulk_delete_and_empty_enforce_documents_delete_permission(): void
    {
        Storage::fake((string) config('filesystems.private_disk', 's3'));
        [$owner, $business] = $this->setupWorkspace();

        Sanctum::actingAs($owner);
        $doc = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('protected.png'),
            'title' => 'Protected',
            'folder' => 'general',
        ])->assertCreated()->json('document');

        $viewer = User::factory()->create();
        $viewerRole = app(RoleService::class)->resolveRole($business, 'viewer');
        $business->users()->attach($viewer->id, [
            'role' => 'viewer',
            'role_id' => $viewerRole?->id,
            'status' => 'active',
        ]);
        $viewer->update(['active_business_id' => $business->id]);

        Sanctum::actingAs($viewer);

        $this->postJson('/api/documents/bulk-delete', [
            'ids' => [$doc['id']],
        ])->assertForbidden();

        $this->deleteJson('/api/documents/empty', [
            'confirmation' => 'EMPTY VAULT',
        ])->assertForbidden();

        $this->assertDatabaseHas('company_documents', ['id' => $doc['id']], 'tenant');
    }

    public function test_export_all_compresses_vault_documents_into_zip_archive(): void
    {
        Storage::fake((string) config('filesystems.private_disk', 's3'));
        [$owner] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('receipt.png'),
            'title' => 'Receipt A',
            'folder' => 'general',
        ])->assertCreated();

        $this->post('/api/documents', [
            'file' => UploadedFile::fake()->image('receipt.png'),
            'title' => 'Receipt B',
            'folder' => 'general',
        ])->assertCreated();

        $this->post('/api/documents', [
            'file' => UploadedFile::fake()->create('contract.pdf', 12, 'application/pdf'),
            'title' => 'Contract',
            'folder' => 'contracts',
        ])->assertCreated();

        $response = $this->get('/api/documents/export-all');
        $response->assertOk();
        $this->assertStringContainsString('application/zip', (string) $response->headers->get('content-type'));

        $file = $response->getFile();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()) === true);
        $this->assertSame(3, $zip->numFiles);

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertContains('general/receipt.png', $entries);
        $this->assertContains('general/receipt-2.png', $entries);
        $this->assertContains('contracts/contract.pdf', $entries);
    }

    public function test_attach_links_existing_vault_document_to_invoice(): void
    {
        Storage::fake((string) config('filesystems.private_disk', 's3'));
        [$owner] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $doc = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->create('lpo-2026.pdf', 10, 'application/pdf'),
            'title' => 'LPO 2026',
            'folder' => 'contracts',
        ])->assertCreated()->json('document');

        $this->postJson('/api/documents/attach', [
            'document_ids' => [$doc['id']],
            'entity_type' => 'invoice',
            'entity_id' => 42,
        ])
            ->assertOk()
            ->assertJsonPath('documents.0.entity_type', 'invoice')
            ->assertJsonPath('documents.0.entity_id', 42);

        $this->getJson('/api/documents?entity_type=invoice&entity_id=42')
            ->assertOk()
            ->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.id', $doc['id']);
    }

    public function test_upload_and_attach_accept_invoice_uuid_as_entity_id(): void
    {
        Storage::fake((string) config('filesystems.private_disk', 's3'));
        [$owner, $business] = $this->setupWorkspace();
        Sanctum::actingAs($owner);

        $customer = \Modules\Customers\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Client',
            'phone' => '+2348030001111',
        ]);

        $invoice = \Modules\Invoicing\Models\Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-2026-9901',
            'public_token' => \Illuminate\Support\Str::random(24),
            'document_type' => 'invoice',
            'status' => 'draft',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 100000,
            'total_kobo' => 100000,
            'net_payable_kobo' => 100000,
            'balance_kobo' => 100000,
        ]);

        $uploaded = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->create('signed-lpo.pdf', 10, 'application/pdf'),
            'folder' => 'invoices',
            'entity_type' => 'invoice',
            'entity_id' => $invoice->uuid,
        ])->assertCreated()->json('document');

        $this->assertSame($invoice->id, $uploaded['entity_id']);

        $vaultDoc = $this->post('/api/documents', [
            'file' => UploadedFile::fake()->create('existing-contract.pdf', 10, 'application/pdf'),
            'folder' => 'contracts',
        ])->assertCreated()->json('document');

        $this->postJson('/api/documents/attach', [
            'document_ids' => [$vaultDoc['id']],
            'entity_type' => 'invoice',
            'entity_id' => $invoice->uuid,
        ])->assertOk()->assertJsonPath('documents.0.entity_id', $invoice->id);

        $this->getJson("/api/documents?entity_type=invoice&entity_id={$invoice->uuid}")
            ->assertOk()
            ->assertJsonCount(2, 'documents');
    }
}
