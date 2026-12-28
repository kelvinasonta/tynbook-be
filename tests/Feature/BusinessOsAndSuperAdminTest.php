<?php

namespace Tests\Feature;

use Modules\Notifications\Events\BusinessActivityBroadcast;
use Modules\Notifications\Events\InAppNotificationCreated;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Payments\Models\Payment;
use Modules\Shared\Models\Tenant\Task;
use Modules\Auth\Models\User;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessOsAndSuperAdminTest extends TestCase
{
    use RefreshDatabase;

    private function registerCompany(string $email, string $bizName): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Owner '.$bizName,
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();

        return [
            $user,
            Business::where('uuid', $res->json('business.id'))->firstOrFail(),
        ];
    }

    public function test_reverb_notifications_channels_and_in_app_feed(): void
    {
        Event::fake([InAppNotificationCreated::class, BusinessActivityBroadcast::class]);
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-reverb-app',
        ]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');

        [$ownerA, $bizA] = $this->registerCompany('reverb-a@tynbook.ng', 'Reverb Alpha Ltd');
        [$ownerB, $bizB] = $this->registerCompany('reverb-b@tynbook.ng', 'Reverb Beta Ltd');

        // Channel authorization callbacks prevent cross-tenant socket subscription
        Sanctum::actingAs($ownerA);
        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-business.{$bizA->id}",
        ])->assertOk();

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-business.{$bizB->id}",
        ])->assertForbidden();

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-admin.platform',
        ])->assertForbidden();

        // Trigger live Reverb pulse & in-app notification
        $pulseRes = $this->postJson('/api/notifications/test-pulse')->assertOk();
        $notifId = $pulseRes->json('notification.id');

        Event::assertDispatched(InAppNotificationCreated::class, function ($event) use ($bizA, $ownerA) {
            return $event->businessId === $bizA->id && $event->userId === $ownerA->id;
        });

        $listRes = $this->getJson('/api/notifications')->assertOk();
        $listRes->assertJsonPath('unread_count', 1);

        $this->postJson("/api/notifications/{$notifId}/read")->assertOk();
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 0);

        $this->postJson('/api/notifications/test-pulse')->assertOk();
        $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('marked_count', 1);

        // Tenant B cannot see Tenant A's notifications
        Sanctum::actingAs($ownerB);
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_finance_os_expenses_virtual_accounts_reconciliation_and_bi(): void
    {
        [$owner, $biz] = $this->registerCompany('fin@tynbook.ng', 'Zest Finance OS');
        Sanctum::actingAs($owner);

        // Create customer & paid invoice to verify BI revenue calculation
        $custRes = $this->postJson('/api/customers', [
            'name' => 'Kola Trading',
            'phone' => '08030001111',
            'email' => 'kola@trading.ng',
        ])->assertCreated();
        $custId = $custRes->json('customer.id');

        $invRes = $this->postJson('/api/invoices', [
            'customer_id' => $custId,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [['description' => 'Monthly Retainer', 'quantity' => 1, 'unit_price_kobo' => 500_000_00]],
        ])->assertCreated();
        $invId = $invRes->json('invoice.id');
        $netPayable = $invRes->json('invoice.net_payable_kobo');

        $payRes = $this->postJson("/api/invoices/{$invId}/payments", [
            'amount_kobo' => $netPayable,
            'method' => 'bank_transfer',
            'reference' => 'NIP-BI-001',
        ])->assertCreated();
        $payId = $payRes->json('payment.id');

        // Seed default workflows so expense approval request auto-creates in-app notification
        $this->getJson('/api/workflows')->assertOk();

        // Submit expense for approval
        $expRes = $this->postJson('/api/finance/expenses', [
            'title' => 'Cloud Server Hosting',
            'category' => 'infrastructure',
            'vendor_name' => 'MainOne DC',
            'amount_kobo' => 120_000_00,
            'expense_date' => now()->toDateString(),
            'submit_for_approval' => true,
        ])->assertCreated();
        $expenseId = $expRes->json('expense.id');
        $this->assertSame('pending_approval', $expRes->json('expense.status'));

        // Notification created via central workflow engine
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'Expense Approval Needed']);

        // Approve & mark paid
        $this->postJson("/api/finance/expenses/{$expenseId}/decide", [
            'decision' => 'paid',
        ])->assertOk()->assertJsonPath('expense.status', 'paid');

        // Record non-invoice income, Virtual Account & Bank Reconciliation
        $this->postJson('/api/finance/income', [
            'title' => 'Advisory Retainer Fee',
            'source' => 'consulting',
            'amount_kobo' => 80_000_00,
            'received_date' => now()->toDateString(),
        ])->assertCreated();

        $this->postJson('/api/finance/virtual-accounts', [
            'customer_id' => $custId,
            'account_name' => 'Zest / Kola Trading',
            'bank_name' => 'Wema Bank',
        ])->assertCreated()->assertJsonPath('virtual_account.status', 'active');

        $txRes = $this->postJson('/api/finance/bank-transactions', [
            'transaction_date' => now()->toDateString(),
            'direction' => 'credit',
            'amount_kobo' => $netPayable,
            'description' => 'NIP Transfer NIP-BI-001',
            'external_ref' => 'BNK-001',
        ])->assertCreated();
        $txId = $txRes->json('bank_transaction.id');

        $this->postJson("/api/finance/bank-transactions/{$txId}/reconcile", [
            'reconciled_type' => 'payment',
            'reconciled_id' => Payment::where('uuid', $payId)->firstOrFail()->id,
        ])->assertOk()->assertJsonPath('bank_transaction.status', 'reconciled');

        // Verify BI Dashboard P&L accuracy in kobo
        $biRes = $this->getJson('/api/bi/dashboard')->assertOk();
        $expectedCollected = $netPayable + 80_000_00;
        $biRes->assertJsonPath('profit_and_loss.cash_collected_kobo', $expectedCollected)
            ->assertJsonPath('profit_and_loss.operating_expenses_kobo', 120_000_00)
            ->assertJsonPath('profit_and_loss.net_cash_profit_kobo', $expectedCollected - 120_000_00);
    }

    public function test_crm_sales_orders_and_optional_inventory_workflow_integration(): void
    {
        if (! \Nwidart\Modules\Facades\Module::isEnabled('Inventory') || ! \Nwidart\Modules\Facades\Module::isEnabled('Crm')) {
            $this->markTestSkipped('Inventory/Crm modules are disabled for MVP.');
        }

        [$owner, $biz] = $this->registerCompany('ops@tynbook.ng', 'Nexus Supply Co');
        Sanctum::actingAs($owner);

        // Inventory is disabled by default -> 403
        $this->getJson('/api/inventory/overview')->assertForbidden();

        // Enable Inventory module
        $this->putJson('/api/modules', [
            'enabled_modules' => ['finance', 'crm', 'sales_orders', 'inventory', 'workforce', 'operations', 'documents', 'communications', 'workflows', 'bi'],
        ])->assertOk();

        // Seed workflow rules
        $this->getJson('/api/workflows')->assertOk();

        // Create Warehouse, Supplier, Inventory Item & PO
        $whId = $this->postJson('/api/inventory/warehouses', [
            'name' => 'Lagos Ikeja Hub',
            'code' => 'LAG-01',
            'is_default' => true,
        ])->assertCreated()->json('warehouse.id');

        $supId = $this->postJson('/api/inventory/suppliers', [
            'name' => 'Dangote Packaging Ltd',
            'phone' => '08022223333',
        ])->assertCreated()->json('supplier.id');

        $itemId = $this->postJson('/api/inventory/items', [
            'warehouse_id' => $whId,
            'sku' => 'SOLAR-INV-5KW',
            'name' => '5kVA Hybrid Inverter',
            'quantity_on_hand' => 10,
            'reorder_level' => 4,
            'unit_cost_kobo' => 400_000_00,
            'selling_price_kobo' => 550_000_00,
        ])->assertCreated()->json('item.id');

        $poId = $this->postJson('/api/inventory/purchase-orders', [
            'supplier_id' => $supId,
            'warehouse_id' => $whId,
            'order_date' => now()->toDateString(),
            'items' => [[
                'inventory_item_id' => $itemId,
                'description' => '5kVA Hybrid Inverter Restock',
                'quantity_ordered' => 5,
                'unit_cost_kobo' => 400_000_00,
            ]],
        ])->assertCreated()->json('purchase_order.id');

        $this->postJson("/api/inventory/purchase-orders/{$poId}/receive", [
            'record_expense' => true,
        ])->assertOk()->assertJsonPath('purchase_order.status', 'received');

        // Stock is now 15
        $this->getJson('/api/inventory/overview')->assertOk()
            ->assertJsonPath('summary.total_stock_units', 15);

        // CRM: Create Lead -> Convert to Customer -> Create Deal -> Close Won
        $leadId = $this->postJson('/api/crm/leads', [
            'name' => 'Amaka Obi',
            'company_name' => 'Victoria Solar Clinics',
            'email' => 'amaka@vsc.ng',
            'phone' => '08091112222',
            'estimated_value_kobo' => 6_600_000_00,
        ])->assertCreated()->json('lead.id');

        $convRes = $this->postJson("/api/crm/leads/{$leadId}/convert")->assertCreated();
        $custId = $convRes->json('customer.id');
        $this->assertNotNull($custId);

        // Duplicate conversion blocked cleanly
        $this->postJson("/api/crm/leads/{$leadId}/convert")->assertUnprocessable();

        // Create Sales Order for 12 inverters (15 - 12 = 3 <= reorder_level 4 -> triggers low stock!)
        $soId = $this->postJson('/api/sales-orders', [
            'customer_id' => $custId,
            'warehouse_id' => $whId,
            'order_date' => now()->toDateString(),
            'items' => [[
                'inventory_item_id' => $itemId,
                'description' => '5kVA Hybrid Inverter',
                'quantity' => 12,
                'unit_price_kobo' => 550_000_00,
            ]],
        ])->assertCreated()->json('sales_order.id');

        $this->postJson("/api/sales-orders/{$soId}/confirm")->assertOk()->assertJsonPath('sales_order.status', 'confirmed');
        $this->postJson("/api/sales-orders/{$soId}/fulfil")->assertOk()
            ->assertJsonPath('sales_order.status', 'fulfilled')
            ->assertJsonPath('sales_order.stock_deducted', true);

        // Verify stock dropped to 3 & Low-Stock workflow triggered both Notification + Restock Task!
        $this->getJson('/api/inventory/overview')->assertOk()
            ->assertJsonPath('summary.total_stock_units', 3)
            ->assertJsonPath('summary.low_stock_count', 1);

        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'Low Stock Alert: 5kVA Hybrid Inverter']);

        $this->getJson('/api/operations/tasks')->assertOk()
            ->assertJsonFragment(['title' => 'Reorder 5kVA Hybrid Inverter (SOLAR-INV-5KW)']);

        // Convert Sales Order to formal Invoice once cleanly
        $this->postJson("/api/sales-orders/{$soId}/convert-to-invoice")
            ->assertCreated()
            ->assertJsonPath('invoice.document_type', 'invoice');

        $this->postJson("/api/sales-orders/{$soId}/convert-to-invoice")->assertUnprocessable();
    }

    public function test_workforce_operations_document_vault_and_support_tickets(): void
    {
        if (! \Nwidart\Modules\Facades\Module::isEnabled('Operations')) {
            $this->markTestSkipped('Operations module is disabled for MVP.');
        }

        Storage::fake('local');
        [$owner, $biz] = $this->registerCompany('work@tynbook.ng', 'Apex Studios Ltd');
        [$otherOwner] = $this->registerCompany('other@tynbook.ng', 'Other Corp');

        Sanctum::actingAs($owner);

        $deptId = $this->postJson('/api/operations/departments', [
            'name' => 'Engineering',
            'code' => 'ENG',
        ])->assertCreated()->json('department.id');

        $this->putJson("/api/operations/employees/{$owner->id}", [
            'department_id' => $deptId,
            'job_title' => 'CTO',
            'employee_code' => 'EMP-001',
        ])->assertOk()->assertJsonPath('profile.job_title', 'CTO');

        $projId = $this->postJson('/api/operations/projects', [
            'name' => 'ERP Rollout',
            'department_id' => $deptId,
            'budget_kobo' => 2_500_000_00,
        ])->assertCreated()->json('project.id');

        $taskId = $this->postJson('/api/operations/tasks', [
            'project_id' => $projId,
            'title' => 'Deploy Production Reverb',
            'assignee_id' => $owner->id,
            'priority' => 'high',
            'due_date' => now()->addDays(3)->toDateString(),
        ])->assertCreated()->json('task.id');

        $this->getJson('/api/workflows')->assertOk();
        $this->patchJson("/api/operations/tasks/{$taskId}", ['status' => 'done'])
            ->assertOk()
            ->assertJsonPath('task.status', 'done');

        // Document Vault upload & private download with X-Content-Type-Options: nosniff
        $docRes = $this->post('/api/documents', [
            'title' => 'Signed SLA Contract',
            'folder' => 'contracts',
            'file' => UploadedFile::fake()->create('sla.pdf', 120, 'application/pdf'),
        ])->assertCreated();
        $docId = $docRes->json('document.id');

        $dlRes = $this->get("/api/documents/{$docId}/download")->assertOk();
        $dlRes->assertHeader('X-Content-Type-Options', 'nosniff');

        // Other company cannot download Tenant A's document
        Sanctum::actingAs($otherOwner);
        $this->get("/api/documents/{$docId}/download")->assertNotFound();
    }

    public function test_separate_super_admin_panel_authorization_and_platform_controls(): void
    {
        [$regularOwner, $company] = $this->registerCompany('bizowner@tynbook.ng', 'Regular SME Ltd');
        $superAdmin = User::factory()->create(['email' => 'cto@tynbook.ng']);
        $superAdmin->forceFill(['is_super_admin' => true])->save();

        // 1. Company owners NEVER have access to /api/admin/*
        Sanctum::actingAs($regularOwner);
        $this->getJson('/api/admin/analytics')->assertForbidden();
        $this->getJson('/api/admin/companies')->assertForbidden();
        $this->postJson('/api/admin/maintenance', ['enabled' => true])->assertForbidden();

        // Company creates support ticket
        $tktRes = $this->postJson('/api/support-tickets', [
            'subject' => 'Need Paystack Webhook Assistance',
            'priority' => 'high',
            'message' => 'Please verify our live webhook URL setup.',
        ])->assertCreated();
        $tktId = $tktRes->json('ticket.id');
        $tktUuid = $tktRes->json('ticket.id');

        // 2. Super Admin executes complete platform controls
        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/admin/analytics')->assertOk()->assertJsonPath('metrics.total_companies', 1);
        $this->getJson('/api/admin/health')->assertOk();

        // Create company directly from Admin Panel -> auto provisions isolated tenant schema
        $createdCompanyRes = $this->postJson('/api/admin/companies', [
            'name' => 'Admin Provisioned Co',
            'owner_name' => 'Femi AdminCreated',
            'owner_email' => 'femi@admincreated.ng',
            'plan' => 'business',
        ])->assertCreated();
        $newBizUuid = $createdCompanyRes->json('company.id');

        $companyRes = $this->getJson("/api/admin/companies/{$newBizUuid}")
            ->assertOk();
        $this->assertMatchesRegularExpression(
            '/^db_admin_provisioned_co_[a-z0-9]{7}$/',
            (string) $companyRes->json('company.tenant_schema')
        );

        // Suspend regular company -> regular company API calls blocked with 403
        $this->patchJson("/api/admin/companies/{$company->uuid}/status", ['status' => 'suspended'])
            ->assertOk();

        Sanctum::actingAs($regularOwner);
        $this->getJson('/api/dashboard')->assertForbidden();

        // Reactivate company + reply to support ticket + manage CMS + toggle maintenance mode
        Sanctum::actingAs($superAdmin);
        $this->patchJson("/api/admin/companies/{$company->uuid}/status", ['status' => 'active'])
            ->assertOk();

        $this->postJson("/api/admin/support-tickets/{$tktUuid}/reply", [
            'message' => 'We verified your webhook endpoint configuration.',
            'status' => 'resolved',
        ])->assertCreated()->assertJsonPath('ticket.status', 'resolved');

        $this->putJson('/api/admin/cms-pages/security', [
            'title' => 'Security & Tenant Isolation',
            'content' => 'Every company receives physically isolated tables.',
            'is_published' => true,
        ])->assertOk();

        $this->getJson('/api/public/cms/security')
            ->assertOk()
            ->assertJsonPath('page.title', 'Security & Tenant Isolation');

        // Maintenance mode returns 503 for tenants while keeping Super Admin online!
        $this->postJson('/api/admin/maintenance', [
            'enabled' => true,
            'message' => 'Upgrading PostgreSQL schemas',
        ])->assertOk();

        Sanctum::actingAs($regularOwner);
        $this->getJson('/api/dashboard')->assertStatus(503);

        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/admin/analytics')->assertOk();
        $this->postJson('/api/admin/maintenance', ['enabled' => false])->assertOk();
    }

    public function test_document_vault_hardens_uploads_and_blocks_videos_archives_and_spoofed_executables(): void
    {
        [$owner, $company] = $this->registerCompany('vaultmedia@tynbook.ng', 'Vault Media Ltd');
        $company->forceFill([
            'enabled_modules' => ['finance', 'crm', 'sales_orders', 'inventory', 'workforce', 'operations', 'documents', 'communications', 'workflows', 'bi'],
        ])->save();

        Sanctum::actingAs($owner);

        // 1. Valid PDF succeeds and downloads with attachment + nosniff
        $pdfRes = $this->postJson('/api/documents', [
            'title' => 'Tax Clearance',
            'folder' => 'compliance',
            'file' => UploadedFile::fake()->create('tcc.pdf', 120, 'application/pdf'),
        ])->assertCreated();

        $dlPdf = $this->get('/api/documents/'.$pdfRes->json('document.id').'/download')->assertOk();
        $dlPdf->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment;', (string) $dlPdf->headers->get('Content-Disposition'));

        // 2. ZIP / RAR archives rejected on MVP allowlist
        $zipTmp = tempnam(sys_get_temp_dir(), 'vault_zip_');
        $zip = new \ZipArchive;
        $zip->open($zipTmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'TynBook archive');
        $zip->close();
        $zipBytes = (string) file_get_contents($zipTmp);
        @unlink($zipTmp);

        $this->postJson('/api/documents', [
            'title' => 'Monthly Archive',
            'folder' => 'compliance',
            'file' => UploadedFile::fake()->createWithContent('monthly-backup.zip', $zipBytes),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $this->postJson('/api/documents', [
            'title' => 'Vendor RAR',
            'folder' => 'general',
            'file' => UploadedFile::fake()->createWithContent('vendor.rar', "Rar!\x1a\x07\x00".str_repeat("\x00", 32)),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        // 3. Videos rejected on MVP allowlist
        $mp4Header = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 32);
        $this->postJson('/api/documents', [
            'title' => 'Onboarding Walkthrough',
            'folder' => 'hr',
            'file' => UploadedFile::fake()->createWithContent('onboarding.mp4', $mp4Header),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        // 4. Spoofed .php disguised with PDF magic bytes must be rejected by extensions rule
        $this->postJson('/api/documents', [
            'title' => 'Spoofed PHP',
            'folder' => 'general',
            'file' => UploadedFile::fake()->createWithContent('shell.php', '%PDF-1.4 fake'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        // 5. HTML / SVG must be rejected
        $this->postJson('/api/documents', [
            'title' => 'HTML Payload',
            'folder' => 'general',
            'file' => UploadedFile::fake()->createWithContent('phish.html', '<html><script>alert(1)</script></html>'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        // 6. Plan storage quotas: Starter (1 GB), Growth/Business (10 GB), Scale/Enterprise (50 GB)
        $this->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('storage.limit_bytes', 1_073_741_824);

        // Simulate Starter workspace already at 1 GB - 10 bytes
        \Modules\Shared\Models\Tenant\CompanyDocument::create([
            'title' => 'Large Historical Archive',
            'folder' => 'compliance',
            'original_name' => 'large.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1_073_741_814,
            'storage_path' => "tenants/{$company->id}/documents/large.pdf",
            'uploaded_by' => $owner->id,
        ]);

        // Next upload exceeds 1 GB on Starter -> 402
        $this->postJson('/api/documents', [
            'title' => 'Over Quota PDF',
            'folder' => 'general',
            'file' => UploadedFile::fake()->create('over.pdf', 50, 'application/pdf'),
        ])->assertStatus(402);

        // Upgrade to Growth (business) -> 10 GB quota, upload succeeds
        $owner->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();
        $company->forceFill(['plan' => 'growth', 'subscription_status' => 'active'])->save();

        $this->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('storage.limit_bytes', 10_737_418_240);

        $this->postJson('/api/documents', [
            'title' => 'Now Allowed PDF',
            'folder' => 'general',
            'file' => UploadedFile::fake()->create('allowed.pdf', 50, 'application/pdf'),
        ])->assertCreated();

        // Scale (enterprise) -> 50 GB quota
        $owner->forceFill(['plan' => 'scale', 'subscription_status' => 'active'])->save();
        $company->forceFill(['plan' => 'scale', 'subscription_status' => 'active'])->save();

        $this->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('storage.limit_bytes', 53_687_091_200);
    }
}
