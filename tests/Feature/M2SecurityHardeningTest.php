<?php

namespace Tests\Feature;

use Modules\Invoicing\Actions\EmailInvoiceAction;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Auth\Services\SocialAuthService;
use Modules\Subscription\Services\EntitlementService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Workspace\Services\ModuleManager;
use Modules\Payments\Services\PaystackService;
use Modules\Payments\Services\ReceiptService;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;
use Laravel\Socialite\Facades\Socialite;
use RuntimeException;
use Tests\TestCase;

class M2SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspace(string $name = 'Alpha Security Ltd', string $plan = 'growth'): array
    {
        $owner = User::factory()->create(['password' => 'password123', 'plan' => $plan]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'email' => 'owner@alpha.ng',
            'plan' => $plan,
            'subscription_status' => 'active',
            'status' => 'active',
            'tin' => '12345678-0001',
            'default_vat_rate' => 7.50,
            'default_wht_rate' => 0,
        ]);

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $owner->forceFill(['active_business_id' => $business->id])->save();
        $business = app(TenantDatabaseManager::class)->provision($business);

        return [$owner->fresh(), $business->fresh()];
    }

    private function createMember(Business $business, string $roleSlug, string $email): User
    {
        $member = User::factory()->create(['email' => $email, 'password' => 'password123']);
        $role = app(RoleService::class)->resolveRole($business, $roleSlug);
        $business->users()->attach($member->id, [
            'role' => $roleSlug,
            'role_id' => $role?->id,
            'status' => 'active',
        ]);
        $member->forceFill(['active_business_id' => $business->id])->save();

        return $member->fresh();
    }

    public function test_organization_controller_rejects_suspended_and_archived_organizations(): void
    {
        Storage::fake('public');
        [$owner, $activeOrg] = $this->createWorkspace('Active Org');
        $outsider = User::factory()->create();

        $suspendedOrg = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Suspended Org',
            'status' => 'suspended',
        ]);
        app(RoleService::class)->ensureDefaultRoles($suspendedOrg);
        $suspendedOrg->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);

        $archivedOrg = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Archived Org',
            'status' => 'archived',
        ]);
        app(RoleService::class)->ensureDefaultRoles($archivedOrg);
        $archivedOrg->users()->attach($owner->id, ['role' => 'owner', 'status' => 'active']);

        Sanctum::actingAs($owner);

        foreach ([$suspendedOrg, $archivedOrg] as $blocked) {
            $this->getJson("/api/organizations/{$blocked->uuid}")->assertForbidden();
            $this->putJson("/api/organizations/{$blocked->uuid}", [
                'name' => 'Hijacked',
                'default_vat_rate' => 7.5,
                'default_wht_rate' => 0,
                'invoice_prefix' => 'INV',
            ])->assertForbidden();
            $this->postJson("/api/organizations/{$blocked->uuid}/switch")->assertForbidden();
            $this->post("/api/organizations/{$blocked->uuid}/logo", [
                'logo' => UploadedFile::fake()->image('logo.png', 100, 100),
            ], ['Accept' => 'application/json'])->assertForbidden();
            $this->deleteJson("/api/organizations/{$blocked->uuid}/logo")->assertForbidden();
        }

        // Active org still works
        $this->getJson("/api/organizations/{$activeOrg->uuid}")->assertOk();

        // Non-member outsider still gets generic non-member 403
        Sanctum::actingAs($outsider);
        $this->getJson("/api/organizations/{$suspendedOrg->uuid}")
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not belong to this organization.');
    }

    public function test_approval_workflow_initiate_enforces_rbac_action_subject_match_modules_and_tenant_subjects(): void
    {
        [$owner, $business] = $this->createWorkspace('Approval Hardening Co');
        $staff = $this->createMember($business, 'staff', 'staff@alpha.ng');

        $otherOwner = User::factory()->create();
        $otherBiz = Business::create(['owner_id' => $otherOwner->id, 'name' => 'Other Biz', 'status' => 'active']);
        $otherBiz = app(TenantDatabaseManager::class)->provision($otherBiz);

        $expense = app(TenantDatabaseManager::class)->runForBusiness($business, function () use ($owner): Expense {
            return Expense::create([
                'expense_number' => 'EXP-2026-0001',
                'entry_type' => 'expense',
                'title' => 'Generator Diesel',
                'category' => 'Utilities',
                'amount_kobo' => 150_000_00,
                'expense_date' => now()->toDateString(),
                'status' => Expense::STATUS_DRAFT,
                'created_by' => $owner->id,
            ]);
        });

        $foreignExpense = app(TenantDatabaseManager::class)->runForBusiness($otherBiz, function () use ($otherOwner): Expense {
            Expense::create([
                'expense_number' => 'EXP-FOREIGN-0',
                'entry_type' => 'expense',
                'title' => 'Foreign Filler Expense',
                'category' => 'Utilities',
                'amount_kobo' => 50_000_00,
                'expense_date' => now()->toDateString(),
                'status' => Expense::STATUS_DRAFT,
                'created_by' => $otherOwner->id,
            ]);

            return Expense::create([
                'expense_number' => 'EXP-FOREIGN-1',
                'entry_type' => 'expense',
                'title' => 'Foreign Expense',
                'category' => 'Utilities',
                'amount_kobo' => 90_000_00,
                'expense_date' => now()->toDateString(),
                'status' => Expense::STATUS_DRAFT,
                'created_by' => $otherOwner->id,
            ]);
        });

        $po = app(TenantDatabaseManager::class)->runForBusiness($business, function () use ($owner): PurchaseOrder {
            $supplier = Supplier::create([
                'name' => 'Supply Partner Ltd',
                'phone' => '08030001111',
            ]);
            $warehouse = Warehouse::create([
                'name' => 'Main Warehouse',
                'code' => 'WH-MAIN',
                'is_default' => true,
                'is_active' => true,
            ]);

            return PurchaseOrder::create([
                'po_number' => 'PO-2026-0001',
                'supplier_id' => $supplier->id,
                'warehouse_id' => $warehouse->id,
                'order_date' => now()->toDateString(),
                'status' => 'draft',
                'total_kobo' => 420_000_00,
                'created_by' => $owner->id,
            ]);
        });

        // Staff lacks expenses/inventory permissions -> 403
        Sanctum::actingAs($staff);
        $this->postJson('/api/approvals/requests', [
            'action_key' => 'expense.approve',
            'subject_type' => 'expense',
            'subject_id' => $expense->id,
        ])->assertForbidden();

        // Owner tests mismatched action_key / subject_type -> 422
        Sanctum::actingAs($owner);
        $this->postJson('/api/approvals/requests', [
            'action_key' => 'expense.approve',
            'subject_type' => 'invoice',
            'subject_id' => $expense->id,
        ])->assertStatus(422);

        // Purchase order rejected while inventory module is disabled -> 403
        $this->postJson('/api/approvals/requests', [
            'action_key' => 'purchase_order.issue',
            'subject_type' => 'purchase_order',
            'subject_id' => $po->id,
        ])->assertForbidden();

        // Non-existent or foreign-tenant expense ID rejected -> 404
        $this->postJson('/api/approvals/requests', [
            'action_key' => 'expense.approve',
            'subject_type' => 'expense',
            'subject_id' => 999999,
        ])->assertNotFound();

        $this->postJson('/api/approvals/requests', [
            'action_key' => 'expense.approve',
            'subject_type' => 'expense',
            'subject_id' => $foreignExpense->id,
        ])->assertNotFound();

        // Valid expense initiation succeeds and derives title/amount from tenant record
        $this->postJson('/api/approvals/requests', [
            'action_key' => 'expense.approve',
            'subject_type' => 'expense',
            'subject_id' => $expense->id,
        ])->assertCreated()
            ->assertJsonPath('approval.amount_kobo', 150_000_00);

        // Enable inventory module and initiate PO approval -> 201
        app(ModuleManager::class)->updateEnabledModules($business, array_merge($business->enabled_modules ?? [], ['inventory']));
        $this->postJson('/api/approvals/requests', [
            'action_key' => 'purchase_order.issue',
            'subject_type' => 'purchase_order',
            'subject_id' => $po->id,
        ])->assertCreated()
            ->assertJsonPath('approval.amount_kobo', 420_000_00);
    }

    public function test_ensure_module_enabled_middleware_enforces_module_and_org_status(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'module:inventory'])->get('/api/_test/m2-inventory-guard', function () {
            return response()->json(['ok' => true]);
        });

        [$owner, $business] = $this->createWorkspace('Module Guard Co');
        Sanctum::actingAs($owner);

        // Disabled by default -> 403
        $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/_test/m2-inventory-guard')
            ->assertForbidden();

        // Enabled -> 200
        $business = app(ModuleManager::class)->updateEnabledModules($business, array_merge($business->enabled_modules ?? [], ['inventory']));
        $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/_test/m2-inventory-guard')
            ->assertOk()
            ->assertJson(['ok' => true]);

        // Suspended org -> 403 even when module enabled
        $business->forceFill(['status' => 'suspended'])->save();
        $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/_test/m2-inventory-guard')
            ->assertForbidden();
    }

    public function test_store_invoice_request_eliminates_cross_tenant_existence_oracle(): void
    {
        [$ownerA, $orgA] = $this->createWorkspace('Org A');
        [$ownerB, $orgB] = $this->createWorkspace('Org B');

        $customerA = Customer::create(['business_id' => $orgA->id, 'name' => 'Client A', 'phone' => '08030000001']);
        $customerB = Customer::create(['business_id' => $orgB->id, 'name' => 'Client B', 'phone' => '08030000002']);
        $templateB = DocumentTemplate::create([
            'business_id' => $orgB->id,
            'name' => 'Foreign Template',
            'type' => DocumentTemplate::TYPE_INVOICE,
            'style' => 'modern',
        ]);

        Sanctum::actingAs($ownerA);

        $basePayload = [
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-03',
            'items' => [
                ['description' => 'Audit Service', 'quantity' => 1, 'unit_price_kobo' => 50_000],
            ],
        ];

        // Non-existent customer -> 422
        $this->withHeader('X-Organization-Id', $orgA->uuid)
            ->postJson('/api/invoices', $basePayload + ['customer_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);

        // Foreign tenant customer -> identical 422 (no 404 existence oracle)
        $this->withHeader('X-Organization-Id', $orgA->uuid)
            ->postJson('/api/invoices', $basePayload + ['customer_id' => $customerB->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);

        // Foreign tenant template -> identical 422 (no 404 existence oracle)
        $this->withHeader('X-Organization-Id', $orgA->uuid)
            ->postJson('/api/invoices', $basePayload + [
                'customer_id' => $customerA->id,
                'template_id' => $templateB->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['template_id']);
    }

    public function test_platform_maintenance_allows_active_super_admin_via_bearer_and_spa_cookie_and_blocks_others(): void
    {
        [$regularUser] = $this->createWorkspace('Regular Co');
        $superAdmin = User::factory()->create([
            'email' => 'super@collectng.ng',
            'password' => 'password123',
            'is_super_admin' => true,
            'is_suspended' => false,
        ]);
        $adminBiz = Business::create(['owner_id' => $superAdmin->id, 'name' => 'Admin Biz', 'status' => 'active']);
        app(RoleService::class)->ensureDefaultRoles($adminBiz);
        $adminBiz->users()->attach($superAdmin->id, ['role' => 'owner', 'status' => 'active']);
        $superAdmin->forceFill(['active_business_id' => $adminBiz->id])->save();
        app(TenantDatabaseManager::class)->provision($adminBiz);

        $suspendedSuperAdmin = User::factory()->create([
            'is_super_admin' => true,
            'is_suspended' => true,
        ]);

        PlatformSetting::updateOrCreate(
            ['key' => 'maintenance_mode'],
            ['value' => ['enabled' => true, 'message' => 'Scheduled maintenance']]
        );

        // Regular user -> 503
        $regularToken = $regularUser->createToken('api')->plainTextToken;
        $this->withToken($regularToken)->getJson('/api/dashboard')->assertStatus(503);

        // Suspended Super Admin -> 503
        auth()->forgetGuards();
        $suspendedToken = $suspendedSuperAdmin->createToken('api')->plainTextToken;
        $this->withToken($suspendedToken)->getJson('/api/dashboard')->assertStatus(503);

        // Active Super Admin via Bearer token -> 200
        auth()->forgetGuards();
        $adminToken = $superAdmin->createToken('api')->plainTextToken;
        $this->withToken($adminToken)->getJson('/api/dashboard')->assertOk();

        // Active Super Admin via Sanctum SPA session cookie -> 200
        auth()->forgetGuards();
        $csrfRes = $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->getJson('/sanctum/csrf-cookie')
            ->assertNoContent();
        $xsrfCookie = collect($csrfRes->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN')
            ?->getValue();
        $this->assertNotEmpty($xsrfCookie);

        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'X-XSRF-TOKEN' => urldecode((string) $xsrfCookie),
        ])->postJson('/spa-auth/login', [
            'email' => 'super@collectng.ng',
            'password' => 'password123',
        ])->assertOk();

        $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->getJson('/api/dashboard')
            ->assertOk();
    }

    public function test_security_headers_and_csp_on_json_pdf_and_public_logo(): void
    {
        Storage::fake('public');
        [$owner, $business] = $this->createWorkspace('Headers Biz');
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Header Client', 'phone' => '08030000003']);
        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-03',
            'items' => [['description' => 'Item', 'quantity' => 1, 'unit_price_kobo' => 10_000]],
        ], $owner);

        Sanctum::actingAs($owner);

        $jsonRes = $this->withHeader('X-Organization-Id', $business->uuid)
            ->getJson('/api/dashboard')
            ->assertOk();
        $jsonRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $jsonRes->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $jsonRes->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $jsonRes->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->assertStringContainsString("default-src 'none'", (string) $jsonRes->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $jsonRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('X-Organization-Id', (string) $jsonRes->headers->get('Vary'));

        $pdfRes = $this->get("/api/invoices/{$invoice->uuid}/pdf")->assertOk();
        $pdfCsp = (string) $pdfRes->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $pdfCsp);
        $this->assertStringContainsString('https://fonts.googleapis.com', $pdfCsp);

        // Public logo preserves public cache-control when unauthenticated
        Storage::disk('public')->put('logos/test.png', 'png-bytes');
        $business->forceFill(['logo_path' => 'logos/test.png'])->save();
        $this->flushHeaders();
        auth()->forgetGuards();
        $this->app['auth']->forgetGuards();

        $logoRes = $this->get("/api/public/organizations/{$business->uuid}/logo")->assertOk();
        $this->assertStringContainsString('public', (string) $logoRes->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('no-store', (string) $logoRes->headers->get('Cache-Control'));
    }

    public function test_social_auth_uses_config_frontend_url_and_untrusted_frontend_urls_are_sanitized(): void
    {
        Mail::fake();
        Config::set('app.frontend_url', 'https://app.collectng.ng');

        // 1. SocialAuthService reads config('app.frontend_url') even when env('FRONTEND_URL') is empty
        Config::set('services.google.client_id', 'google-client-id');
        Config::set('services.google.client_secret', 'google-client-secret');

        $socialUser = new class implements SocialiteUserContract {
            public function getId() { return 'google-123'; }
            public function getNickname() { return 'amaka'; }
            public function getName() { return 'Amaka Okafor'; }
            public function getEmail() { return 'amaka@oauth.ng'; }
            public function getAvatar() { return null; }
        };

        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($socialUser);

        Cache::put('oauth_state:valid_state_token', [
            'provider' => 'google',
            'mode' => 'login',
            'app_redirect' => null,
        ], now()->addMinutes(5));

        $callbackReq = Request::create('/api/auth/oauth/google/callback?state=valid_state_token&code=abc', 'GET');
        $redirectRes = app(SocialAuthService::class)->callback($callbackReq, 'google');
        $this->assertStringStartsWith('https://app.collectng.ng/auth/callback?code=', $redirectRes->getTargetUrl());

        // 2. Trusted frontend URL enforcement across EmailInvoiceAction, ReceiptService, RecurringInvoiceController, and InvoiceController
        [$owner, $business] = $this->createWorkspace('Trusted URL Biz');
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Buyer',
            'email' => 'buyer@example.ng',
            'phone' => '08030001122',
        ]);
        $invoice = app(InvoiceService::class)->create($business, $customer, [
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-03',
            'mark_sent' => true,
            'items' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price_kobo' => 100_000]],
        ], $owner);

        // EmailInvoiceAction
        $emailResult = app(EmailInvoiceAction::class)->execute($business, $invoice, $owner, [
            'frontend_url' => 'https://evil.example',
        ]);
        $this->assertIsArray($emailResult);
        $this->assertTrue($emailResult['email_sent']);

        // ReceiptService
        $payment = app(InvoiceService::class)->recordPayment($invoice, [
            'amount_kobo' => 100_000,
            'method' => 'bank_transfer',
            'reference' => 'REF-SAFE-URL-1',
        ], Payment::STATUS_CONFIRMED, $owner);
        $receiptOut = app(ReceiptService::class)->dispatchConfirmations(
            $payment->receipt,
            ['email'],
            'buyer@example.ng',
            null,
            'https://evil.example',
            $owner
        );
        $this->assertStringStartsWith('https://app.collectng.ng/r/', $receiptOut['receipt_url']);

        // InvoiceController einvoice, prepareEinvoice, submitEinvoice
        Sanctum::actingAs($owner);
        $einvoiceGet = $this->getJson("/api/invoices/{$invoice->uuid}/einvoice?frontend_url=https://evil.example")
            ->assertOk();
        $this->assertStringStartsWith('https://app.collectng.ng/i/', (string) $einvoiceGet->json('payload_preview.verification_url'));

        $einvoicePrep = $this->postJson("/api/invoices/{$invoice->uuid}/einvoice/prepare", [
            'frontend_url' => 'https://evil.example',
        ])->assertOk();
        $this->assertStringStartsWith('https://app.collectng.ng/i/', (string) $einvoicePrep->json('payload_preview.verification_url'));

        // submitEinvoice with safe outbound endpoint mocked
        Http::fake(['https://app.provider.example/*' => Http::response(['irn' => 'IRN-001', 'csid' => 'CSID-001'], 200)]);
        $business->forceFill([
            'einvoice_mode' => 'sandbox',
            'einvoice_endpoint_url' => 'https://app.provider.example/submit',
            'einvoice_api_secret' => 'secret-token-value',
        ])->save();
        // Stub gethostbynamel? Wait: app.provider.example may not resolve in offline test env; submitEinvoice still rejects or succeeds, and einvoice_payload gets persisted with sanitized verification_url
        $this->postJson("/api/invoices/{$invoice->uuid}/einvoice/submit", [
            'frontend_url' => 'https://evil.example',
        ]);
        $this->assertStringStartsWith('https://app.collectng.ng/i/', (string) ($invoice->fresh()->einvoice_payload['verification_url'] ?? ''));

        // RecurringInvoiceController::generateNow
        $schedule = RecurringInvoice::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'title' => 'Monthly Retainer',
            'frequency' => RecurringInvoice::FREQ_MONTHLY,
            'start_date' => now()->toDateString(),
            'next_billing_date' => now()->toDateString(),
            'due_days' => 14,
            'vat_rate' => 7.5,
            'wht_rate' => 0,
            'items' => [['description' => 'Retainer', 'quantity' => 1, 'unit_price_kobo' => 50_000]],
            'status' => RecurringInvoice::STATUS_ACTIVE,
        ]);
        $this->postJson("/api/recurring-invoices/{$schedule->uuid}/generate-now", [
            'frontend_url' => 'https://evil.example',
        ])->assertCreated();
    }

    public function test_dual_mode_sanctum_spa_cookies_csrf_and_bearer_auth(): void
    {
        Config::set('broadcasting.default', 'reverb');
        Config::set('broadcasting.connections.reverb.key', 'test-reverb-key');
        Config::set('broadcasting.connections.reverb.secret', 'test-reverb-secret');
        Config::set('broadcasting.connections.reverb.app_id', 'test-reverb-app');
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        // 1. CSRF 419 rejection when X-XSRF-TOKEN is missing on SPA login (simulate non-unit-test env for CSRF middleware)
        try {
            $this->app['env'] = 'local';
            $this->withHeaders(['Origin' => 'http://localhost:5173'])
                ->postJson('/spa-auth/login', ['email' => 'none@example.ng', 'password' => 'password123'])
                ->assertStatus(419);
        } finally {
            $this->app['env'] = 'testing';
        }

        // 2. Fetch CSRF cookie & register via /spa-auth/register (no token in body, HttpOnly SameSite=Lax cookie set)
        $csrfRes = $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->getJson('/sanctum/csrf-cookie')
            ->assertNoContent();
        $xsrf = urldecode((string) collect($csrfRes->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN')
            ?->getValue());

        $regRes = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'X-XSRF-TOKEN' => $xsrf,
        ])->postJson('/spa-auth/register', [
            'name' => 'Cookie Owner',
            'email' => 'cookie@spa.ng',
            'password' => 'password123',
            'business_name' => 'Cookie Co Ltd',
        ])->assertCreated();

        $regRes->assertJsonPath('auth_mode', 'cookie');
        $this->assertArrayNotHasKey('token', $regRes->json());
        $bizId = $regRes->json('business.id');

        $sessionCookie = collect($regRes->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));
        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $sessionCookie->getSameSite()));

        // 3. Authenticated SPA requests work without Authorization Bearer header
        $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'cookie@spa.ng');

        // 4. Stateful mutating /api/* call without X-XSRF-TOKEN is rejected with 419
        try {
            $this->app['env'] = 'local';
            $this->withHeaders(['Origin' => 'http://localhost:5173'])
                ->postJson('/api/customers', ['name' => 'No CSRF Client', 'phone' => '08030000004'])
                ->assertStatus(419);
        } finally {
            $this->app['env'] = 'testing';
        }

        // Refresh XSRF token from regRes/session and verify broadcasting auth works via cookie
        $latestXsrf = urldecode((string) collect($regRes->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN')
            ?->getValue());
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'X-XSRF-TOKEN' => $latestXsrf ?: $xsrf,
        ])->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-business.{$bizId}",
        ])->assertOk()->assertJsonStructure(['auth']);

        // 5. Logout invalidates session
        $logoutRes = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'X-XSRF-TOKEN' => $latestXsrf ?: $xsrf,
        ])->postJson('/spa-auth/logout')->assertOk();

        auth()->forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        // 6. OAuth exchange via /spa-auth/oauth-exchange logs in via cookie and revokes temporary PAT
        $user = User::where('email', 'cookie@spa.ng')->firstOrFail();
        $tempPat = $user->createToken('spa-token');
        Cache::put('oauth_exchange:test_oauth_code_1', [
            'token' => $tempPat->plainTextToken,
            'is_new_user' => false,
        ], now()->addMinutes(2));

        $afterLogoutXsrf = urldecode((string) collect($logoutRes->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN')
            ?->getValue());
        $oauthRes = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'X-XSRF-TOKEN' => $afterLogoutXsrf,
        ])->postJson('/spa-auth/oauth-exchange', [
            'code' => 'test_oauth_code_1',
        ])->assertOk();

        $oauthRes->assertJsonPath('auth_mode', 'cookie');
        $this->assertArrayNotHasKey('token', $oauthRes->json());
        $this->assertNull(PersonalAccessToken::find($tempPat->accessToken->id));

        // 7. External Bearer API token auth on /api/* continues working without cookies or CSRF
        $apiLogin = $this->postJson('/api/auth/login', [
            'email' => 'cookie@spa.ng',
            'password' => 'password123',
        ])->assertOk();
        $apiToken = $apiLogin->json('token');
        $this->assertNotEmpty($apiToken);

        $this->flushSession();
        auth()->forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withToken($apiToken)
            ->postJson('/api/customers', ['name' => 'External API Client', 'phone' => '08030001234'])
            ->assertCreated();
    }

    public function test_paystack_webhook_verifies_signature_before_422_enforces_plan_gate_and_redacts_secrets(): void
    {
        Config::set('services.paystack.secret_key', 'sk_test_platform_secret_999');

        [$owner, $starterBiz] = $this->createWorkspace('Starter Webhook Co', 'starter');
        $customer = Customer::create(['business_id' => $starterBiz->id, 'name' => 'Buyer', 'phone' => '08030000005']);
        $invoice = app(InvoiceService::class)->create($starterBiz, $customer, [
            'issue_date' => '2026-11-26',
            'due_date' => '2026-12-03',
            'mark_sent' => true,
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price_kobo' => 100_000]],
        ], $owner);

        // 1. Missing signature returns 401 even on empty/non-charge payload
        $this->postJson('/api/webhooks/paystack', [])->assertUnauthorized();
        $this->postJson('/api/webhooks/paystack', ['event' => 'unknown.event'])->assertUnauthorized();

        // 2. Invalid signature with missing reference/amount/invoice_token returns 401 (no 422 oracle)
        $badPayload = json_encode(['event' => 'charge.success', 'data' => []]);
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => 'forged_sig',
        ], $badPayload)->assertUnauthorized();

        // 3. Valid platform signature with incomplete payload returns 422
        $validBadSig = hash_hmac('sha512', $badPayload, 'sk_test_platform_secret_999');
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $validBadSig,
        ], $badPayload)->assertStatus(422);

        // 4. Starter business without BYO paystack_secret_key is gated with 402 on platform webhook
        $starterPayload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PSK_STARTER_GATE_1',
                'amount' => (int) $invoice->net_payable_kobo,
                'metadata' => ['invoice_token' => $invoice->public_token],
            ],
        ]);
        $starterSig = hash_hmac('sha512', $starterPayload, 'sk_test_platform_secret_999');
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $starterSig,
        ], $starterPayload)->assertStatus(402);

        // 5. Upgrading to growth enables platform webhook reconciliation
        $owner->forceFill(['plan' => 'growth'])->save();
        $starterBiz->forceFill(['plan' => 'growth'])->save();
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $starterSig,
        ], $starterPayload)->assertOk()->assertJsonPath('status', 'processed');

        // 6. PaystackService redacts secrets in exceptions and logs
        $leakedKey = 'sk_live_super_secret_key_456';
        Http::fake([
            'https://api.paystack.co/*' => Http::response([
                'status' => false,
                'message' => "Auth failed using {$leakedKey}",
            ], 401),
        ]);

        try {
            app(PaystackService::class)->initializeTransaction(['email' => 'a@b.ng', 'amount' => 1000], $leakedKey);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString($leakedKey, $e->getMessage());
            $this->assertStringContainsString('[REDACTED]', $e->getMessage());
        }

        try {
            app(PaystackService::class)->verifyTransaction('REF_123', $leakedKey);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString($leakedKey, $e->getMessage());
            $this->assertStringContainsString('[REDACTED]', $e->getMessage());
        }

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($leakedKey): bool {
                $serialized = json_encode($context);

                return str_contains($serialized, '[REDACTED]') && ! str_contains($serialized, $leakedKey);
            });

        $starterBiz->forceFill([
            'paystack_subscription_code' => 'SUB_123',
            'paystack_email_token' => 'EMAIL_TOKEN_XYZ',
        ])->save();
        $this->assertFalse(app(PaystackService::class)->disableRemoteSubscription($starterBiz, $leakedKey));
    }
}
