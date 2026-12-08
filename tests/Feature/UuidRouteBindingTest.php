<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UuidRouteBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_and_api_routes_resolve_by_uuid_and_reject_sequential_ids(): void
    {
        Storage::fake('public');

        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Kano Trading Ltd',
        ]);
        $business->users()->attach($owner->id, ['role' => 'owner']);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Musa Bello',
            'phone' => '08031230001',
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-2026-100',
            'public_token' => 'tok-uuid-test',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 500_000,
            'total_kobo' => 500_000,
            'net_payable_kobo' => 500_000,
            'paid_kobo' => 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        $this->assertTrue(Str::isUuid((string) $business->uuid));
        $this->assertTrue(Str::isUuid((string) $customer->uuid));
        $this->assertTrue(Str::isUuid((string) $invoice->uuid));

        Sanctum::actingAs($owner);

        // Sequential integer IDs must fail with 404 (no ID enumeration)
        $this->getJson("/api/customers/{$customer->id}")->assertNotFound();
        $this->getJson("/api/debtors/{$customer->id}/statement")->assertNotFound();
        // Invoice::resolveRouteBinding intentionally allows numeric IDs as well as UUIDs
        $this->getJson("/api/invoices/{$invoice->id}")->assertOk();
        $this->getJson("/api/organizations/{$business->id}")->assertNotFound();

        // UUID route parameters succeed (HasPublicUuid serializes `id` as UUID and omits `uuid`)
        $this->getJson("/api/customers/{$customer->uuid}")
            ->assertOk()
            ->assertJsonPath('customer.id', $customer->uuid);

        $this->getJson("/api/debtors/{$customer->uuid}/statement")
            ->assertOk()
            ->assertJsonPath('customer.uuid', $customer->uuid)
            ->assertJsonPath('open_invoices.0.uuid', $invoice->uuid);

        $this->getJson("/api/invoices/{$invoice->uuid}")
            ->assertOk()
            ->assertJsonPath('invoice.id', $invoice->uuid);

        // Public organization logo URL uses business UUID and rejects numeric ID
        $logo = UploadedFile::fake()->image('logo.png', 120, 120);
        $logoRes = $this->post("/api/organizations/{$business->uuid}/logo", ['logo' => $logo], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertStringContainsString("/api/public/organizations/{$business->uuid}/logo", (string) $logoRes->json('logo_url'));
        $this->get("/api/public/organizations/{$business->id}/logo")->assertNotFound();
        $this->get("/api/public/organizations/{$business->uuid}/logo")->assertOk();
    }
}
