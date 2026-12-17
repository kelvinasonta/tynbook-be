<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_import_customers_from_csv_and_skip_duplicates(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Import Test Ltd',
            'email' => 'owner@importtest.ng',
            'phone' => '08011112222',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        Customer::create([
            'business_id' => $business->id,
            'name' => 'Existing Client',
            'phone' => '08099990000',
            'email' => 'existing@client.ng',
        ]);

        Sanctum::actingAs($user);

        $csv = implode("\n", [
            'name,company_name,phone,email,tin,credit_limit_ngn,payment_terms_days',
            'Ada Obi,Obi Ventures,08012345678,ada@obi.ng,TIN-101,250000,30',
            'Existing Client,Dup Ltd,08099990000,existing@client.ng,,100000,14',
            ',Missing Name,08055556666,noname@test.ng,,,14',
        ]);

        $file = UploadedFile::fake()->createWithContent('customers.csv', $csv);

        $this->post('/api/customers/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'imported_count' => 1,
                'skipped_count' => 1,
            ]);

        $this->assertDatabaseHas('customers', [
            'business_id' => $business->id,
            'name' => 'Ada Obi',
            'company_name' => 'Obi Ventures',
            'phone' => '08012345678',
            'email' => 'ada@obi.ng',
            'credit_limit_kobo' => 25000000,
            'payment_terms_days' => 30,
        ]);
    }

    public function test_owner_can_import_customers_from_xlsx_and_microsoft_outlook_headers(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Excel Import Ltd',
            'email' => 'owner@excel.ng',
            'phone' => '08022223333',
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

        $tmpPath = tempnam(sys_get_temp_dir(), 'cust_xlsx_').'.xlsx';
        $zip = new \ZipArchive();
        $zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>First Name</t></si><si><t>Last Name</t></si><si><t>Company</t></si><si><t>Mobile Phone</t></si><si><t>E-mail Address</t></si><si><t>Job Title</t></si><si><t>Tunde</t></si><si><t>Bakare</t></si><si><t>Bakare Logistics</t></si><si><t>08077778888</t></si><si><t>tunde@bakare.ng</t></si><si><t>Finance Lead</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c><c r="E1" t="s"><v>4</v></c><c r="F1" t="s"><v>5</v></c></row><row r="2"><c r="A2" t="s"><v>6</v></c><c r="B2" t="s"><v>7</v></c><c r="C2" t="s"><v>8</v></c><c r="D2" t="s"><v>9</v></c><c r="E2" t="s"><v>10</v></c><c r="F2" t="s"><v>11</v></c></row></sheetData></worksheet>');
        $zip->close();

        $file = new UploadedFile(
            $tmpPath,
            'outlook-contacts.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $this->post('/api/customers/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'imported_count' => 1,
                'skipped_count' => 0,
            ]);

        @unlink($tmpPath);

        $this->assertDatabaseHas('customers', [
            'business_id' => $business->id,
            'name' => 'Tunde Bakare',
            'company_name' => 'Bakare Logistics',
            'phone' => '08077778888',
            'email' => 'tunde@bakare.ng',
            'designation' => 'Finance Lead',
        ]);
    }

    public function test_oauth_contact_sync_connect_and_microsoft_callback(): void
    {
        config([
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
            'services.microsoft.client_id' => 'ms-client-id',
            'services.microsoft.client_secret' => 'ms-client-secret',
            'services.microsoft.tenant' => 'common',
            'services.microsoft.redirect' => 'http://localhost:5173/api/customers/import/oauth/microsoft/callback',
        ]);

        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'OAuth Sync Ltd',
            'email' => 'owner@sync.ng',
            'phone' => '08033334444',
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

        // Unconfigured Google returns 503 with clear message
        $this->postJson('/api/customers/import/oauth/google/connect')
            ->assertStatus(503)
            ->assertJsonPath('code', 'provider_not_configured');

        // Configured Microsoft returns auth_url with state
        $connectResp = $this->postJson('/api/customers/import/oauth/microsoft/connect', [
            'frontend_url' => 'http://localhost:5173',
        ])->assertOk();

        $authUrl = (string) $connectResp->json('auth_url');
        $this->assertStringContainsString('login.microsoftonline.com', $authUrl);
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);
        $state = $query['state'] ?? '';
        $this->assertNotEmpty($state);

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'ms-access-token'], 200),
            'graph.microsoft.com/*' => Http::response([
                'value' => [
                    [
                        'displayName' => 'Ngozi Eze',
                        'companyName' => 'Eze Holdings',
                        'jobTitle' => 'CFO',
                        'department' => 'Finance',
                        'mobilePhone' => '08044445555',
                        'businessPhones' => [],
                        'emailAddresses' => [['address' => 'ngozi@ezeholdings.ng']],
                        'businessAddress' => ['street' => '12 Marina', 'city' => 'Lagos'],
                    ],
                ],
            ], 200),
        ]);

        $callbackResp = $this->get("/api/customers/import/oauth/microsoft/callback?state={$state}&code=auth-code-123");
        $callbackResp->assertRedirect('http://localhost:5173/customers?import_provider=microsoft&imported=1&skipped=0');

        $this->assertDatabaseHas('customers', [
            'business_id' => $business->id,
            'name' => 'Ngozi Eze',
            'company_name' => 'Eze Holdings',
            'phone' => '08044445555',
            'email' => 'ngozi@ezeholdings.ng',
            'designation' => 'CFO',
        ]);
    }

    public function test_owner_can_import_windows_1252_encoded_csv(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Encoding Test Ltd',
            'email' => 'owner@encoding.ng',
            'phone' => '08055556666',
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

        $utf8Csv = "name,company_name,phone,email\nChloé Mensah,Café Lagos Ltd,08066667777,chloe@cafelagos.ng\n";
        $win1252Csv = mb_convert_encoding($utf8Csv, 'Windows-1252', 'UTF-8');
        $file = UploadedFile::fake()->createWithContent('ansi-contacts.csv', $win1252Csv);

        $this->post('/api/customers/import', [
            'file' => $file,
            'encoding' => 'Windows-1252',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['imported_count' => 1]);

        $this->assertDatabaseHas('customers', [
            'business_id' => $business->id,
            'name' => 'Chloé Mensah',
            'company_name' => 'Café Lagos Ltd',
        ]);
    }

    public function test_inspect_and_overwrite_duplicate_mode_with_field_map(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Overwrite Test Ltd',
            'email' => 'owner@overwrite.ng',
            'phone' => '08088889999',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        $existing = Customer::create([
            'business_id' => $business->id,
            'name' => 'Old Name',
            'company_name' => 'Old Co',
            'phone' => '08011223344',
        ]);

        Sanctum::actingAs($user);

        $csv = "Client,Org,Mobile\nUpdated Name,New Co Ltd,08011223344\n";
        $file = UploadedFile::fake()->createWithContent('mapped.csv', $csv);

        $this->post('/api/customers/import/inspect', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'headers' => ['Client', 'Org', 'Mobile'],
                'total_rows' => 1,
            ]);

        $file2 = UploadedFile::fake()->createWithContent('mapped.csv', $csv);
        $this->post('/api/customers/import', [
            'file' => $file2,
            'duplicate_mode' => 'overwrite',
            'field_map' => json_encode([
                'Client' => 'name',
                'Org' => 'company_name',
                'Mobile' => 'phone',
            ]),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'imported_count' => 0,
                'updated_count' => 1,
                'skipped_count' => 0,
            ]);

        $this->assertSame('Updated Name', $existing->fresh()->name);
        $this->assertSame('New Co Ltd', $existing->fresh()->company_name);
    }

    public function test_unmapped_columns_can_be_saved_as_custom_fields(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Custom Fields Ltd',
            'email' => 'owner@customfields.ng',
            'phone' => '08099998888',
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

        $csv = "Name,Phone,Region,Account Manager\nSadiq Bello,08012121212,North-Central,Amina\n";
        $file = UploadedFile::fake()->createWithContent('extra-cols.csv', $csv);

        $this->post('/api/customers/import', [
            'file' => $file,
            'field_map' => json_encode([
                'Name' => 'name',
                'Phone' => 'phone',
                'Region' => 'custom_field',
                'Account Manager' => 'custom_field',
            ]),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['imported_count' => 1]);

        $customer = Customer::where('business_id', $business->id)->where('phone', '08012121212')->firstOrFail();
        $this->assertSame([
            'Region' => 'North-Central',
            'Account Manager' => 'Amina',
        ], $customer->custom_fields);
    }

    public function test_export_supports_csv_xlsx_segments_and_limit(): void
    {
        $user = User::factory()->create(['plan' => 'business']);
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Export Test Ltd',
            'email' => 'owner@exporttest.ng',
            'phone' => '08077776666',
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

        $owingCustomer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Debtor One',
            'email' => 'debtor1@example.com',
            'phone' => '08010000001',
            'customer_type' => 'business',
        ]);

        $owingCustomerTwo = Customer::create([
            'business_id' => $business->id,
            'name' => 'Debtor Two',
            'email' => 'debtor2@example.com',
            'phone' => '08010000002',
            'customer_type' => 'individual',
        ]);

        Customer::create([
            'business_id' => $business->id,
            'name' => 'Settled Client',
            'email' => 'settled@example.com',
            'phone' => '08010000003',
            'customer_type' => 'individual',
        ]);

        \Modules\Invoicing\Models\Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $owingCustomer->id,
            'invoice_number' => 'INV-EXP-001',
            'public_token' => 'tok-exp-001',
            'status' => 'sent',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 500000,
            'vat_kobo' => 0,
            'total_kobo' => 500000,
            'net_payable_kobo' => 500000,
            'paid_kobo' => 0,
        ]);

        \Modules\Invoicing\Models\Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $owingCustomerTwo->id,
            'invoice_number' => 'INV-EXP-002',
            'public_token' => 'tok-exp-002',
            'status' => 'sent',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_kobo' => 250000,
            'vat_kobo' => 0,
            'total_kobo' => 250000,
            'net_payable_kobo' => 250000,
            'paid_kobo' => 0,
        ]);

        Sanctum::actingAs($user);

        $csvResponse = $this->get('/api/customers/export?format=csv&segment=owing&sort=balance_desc&limit=1&columns[]=name&columns[]=outstanding_balance');
        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('Debtor One', $csvContent);
        $this->assertStringNotContainsString('Debtor Two', $csvContent);
        $this->assertStringNotContainsString('Settled Client', $csvContent);

        $xlsxResponse = $this->get('/api/customers/export?format=xlsx&segment=all');
        $xlsxResponse->assertOk();
        $xlsxResponse->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_starter_plan_customer_limit_is_enforced_during_bulk_csv_import_and_oauth_connect(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Starter Cap Ltd',
            'email' => 'owner@startercap.ng',
            'phone' => '08077770000',
            'plan' => 'starter',
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        // Pre-populate 49 customers (Starter cap = 50)
        for ($i = 1; $i <= 49; $i++) {
            Customer::create([
                'business_id' => $business->id,
                'name' => "Existing {$i}",
                'phone' => sprintf('0801000%04d', $i),
                'customer_type' => 'business',
            ]);
        }

        Sanctum::actingAs($user);

        // CSV has 3 new customers -> only 1 should be created (50 total), 2 skipped with plan error
        $csv = "Name,Phone,Email\n"
            ."Batch One,08099990001,b1@example.com\n"
            ."Batch Two,08099990002,b2@example.com\n"
            ."Batch Three,08099990003,b3@example.com\n";
        $file = UploadedFile::fake()->createWithContent('batch.csv', $csv);

        $this->post('/api/customers/import', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('imported_count', 1)
            ->assertJsonPath('skipped_count', 2);

        $this->assertSame(50, $business->customers()->count());

        // Now at 50/50 -> OAuth contact sync connect is blocked with 402
        $this->postJson('/api/customers/import/oauth/google/connect')
            ->assertStatus(402)
            ->assertJsonPath('code', 'plan_upgrade_required');
    }
}
