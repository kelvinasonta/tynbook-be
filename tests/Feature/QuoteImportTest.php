<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class QuoteImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_inspect_and_import_quotations_and_proformas(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Import Quotes Ltd',
            'email' => 'owner@impquotes.ng',
            'phone' => '08055552222',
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

        $csv = "Quote No,Type,Client Name,Client Email,Description,Quantity,Amount,Stage\n"
            ."QTN-IMP-101,quotation,Zara Foods Ltd,zara@foods.ng,Website Redesign,2,50000,sent\n"
            ."PRO-IMP-102,proforma,Beta Logistics,beta@logistics.ng,Annual Support,1,120000,approved\n";

        $file1 = UploadedFile::fake()->createWithContent('quotes.csv', $csv);

        $this->post('/api/quotes/import/inspect', ['file' => $file1], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['total_rows' => 2]);

        $file2 = UploadedFile::fake()->createWithContent('quotes.csv', $csv);
        $this->post('/api/quotes/import', [
            'file' => $file2,
            'field_map' => json_encode([
                'Quote No' => 'quote_number',
                'Type' => 'document_type',
                'Client Name' => 'customer_name',
                'Client Email' => 'customer_email',
                'Description' => 'description',
                'Quantity' => 'quantity',
                'Amount' => 'unit_price_ngn',
                'Stage' => 'approval_status',
            ]),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['imported_count' => 2, 'skipped_count' => 0]);

        $this->assertDatabaseHas('invoices', [
            'business_id' => $business->id,
            'invoice_number' => 'QTN-IMP-101',
            'document_type' => Invoice::DOC_QUOTATION,
            'approval_status' => Invoice::APPROVAL_SENT,
            'total_kobo' => 10000000,
        ]);

        $this->assertDatabaseHas('invoices', [
            'business_id' => $business->id,
            'invoice_number' => 'PRO-IMP-102',
            'document_type' => Invoice::DOC_PROFORMA,
            'approval_status' => Invoice::APPROVAL_APPROVED,
            'total_kobo' => 12000000,
        ]);

        // Re-importing same file skips duplicates
        $file3 = UploadedFile::fake()->createWithContent('quotes.csv', $csv);
        $this->post('/api/quotes/import', ['file' => $file3], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['imported_count' => 0, 'skipped_count' => 2]);
    }
}
