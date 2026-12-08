<?php

namespace Database\Seeders;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\ChaserService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $superAdmin = User::firstOrCreate(
            ['email' => 'admin@collectng.ng'],
            [
                'name' => 'Platform CTO',
                'password' => 'password',
            ]
        );
        if (! $superAdmin->is_super_admin) {
            $superAdmin->forceFill(['is_super_admin' => true])->save();
        }

        $user = User::firstOrCreate(
            ['email' => 'demo@collectng.ng'],
            [
                'name' => 'Adebayo Ogunleye',
                'password' => 'password',
            ]
        );

        if ($user->ownedBusinesses()->exists()) {
            $existingBiz = $user->ownedBusinesses()->first();
            if ($existingBiz) {
                app(TenantDatabaseManager::class)->ensureProvisioned($existingBiz);
            }

            return;
        }

        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Zest & Co. Supply Ltd',
            'rc_number' => 'RC 1849203',
            'tin' => '23489102-0001',
            'email' => 'finance@zestsupply.ng',
            'phone' => '+234 803 412 8890',
            'address' => '14 Admiralty Way, Lekki Phase 1, Lagos',
            'bank_name' => 'GTBank (Guaranty Trust Bank)',
            'account_number' => '0123456789',
            'account_name' => 'Zest & Co. Supply Ltd',
            'paystack_payment_link' => 'https://paystack.com/pay/zest-supply-demo',
            'default_vat_rate' => 7.50,
            'default_wht_rate' => 5.00,
            'invoice_prefix' => 'INV',
            'currency' => 'NGN',
            'onboarding_completed_at' => now(),
            'onboarding_step' => 9,
        ]);

        $business->users()->attach($user->id, ['role' => 'owner']);
        app(RoleService::class)->ensureDefaultRoles($business);
        $tenancy = app(TenantDatabaseManager::class);
        $tenancy->provision($business);
        app(WorkflowEngineService::class)->seedDefaults($business);

        $chaserService = app(ChaserService::class);
        $chaserService->seedDefaultRules($business);

        $invoiceService = app(InvoiceService::class);

        $c1 = Customer::create([
            'business_id' => $business->id,
            'name' => 'Chinedu Okafor',
            'company_name' => 'EkoPrime Supermarket Ltd',
            'email' => 'accounts@ekoprime.ng',
            'phone' => '08035551234',
            'tin' => '10928374-0001',
            'address' => 'Plot 22, Victoria Island, Lagos',
            'credit_limit_kobo' => 2_500_000_00,
            'payment_terms_days' => 14,
        ]);

        $c2 = Customer::create([
            'business_id' => $business->id,
            'name' => 'Fatima Danjuma',
            'company_name' => 'Arewa MedCare Clinics',
            'email' => 'billing@arewamedcare.ng',
            'phone' => '08094442211',
            'tin' => '33019284-0001',
            'address' => '8 Aminu Kano Crescent, Wuse II, Abuja',
            'credit_limit_kobo' => 1_800_000_00,
            'payment_terms_days' => 30,
        ]);

        $c3 = Customer::create([
            'business_id' => $business->id,
            'name' => 'Tunde Balogun',
            'company_name' => 'Balogun Hardware & Tools',
            'email' => 'tunde@baloguntools.ng',
            'phone' => '08123334455',
            'address' => 'Alaba International Market, Ojo, Lagos',
            'credit_limit_kobo' => 1_000_000_00,
            'payment_terms_days' => 7,
        ]);

        $c4 = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ngozi Eze',
            'company_name' => 'Emerald Events & Catering',
            'email' => 'ngozi@emeraldevents.ng',
            'phone' => '07069998877',
            'address' => 'GRA Phase 2, Port Harcourt',
            'credit_limit_kobo' => 1_200_000_00,
            'payment_terms_days' => 14,
        ]);

        // 1. Overdue invoice (18 days overdue)
        $inv1 = $invoiceService->create($business, $c1, [
            'issue_date' => now()->subDays(32)->toDateString(),
            'due_date' => now()->subDays(18)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => true,
            'notes' => 'Monthly beverage & dry goods restock.',
            'items' => [
                ['description' => 'Premium Cooking Oil (25L Jerrycans)', 'quantity' => 20, 'unit_price_kobo' => 42_000_00],
                ['description' => 'Parboiled Rice (50kg Bags)', 'quantity' => 10, 'unit_price_kobo' => 78_000_00],
            ],
        ]);
        $inv1->update(['status' => Invoice::STATUS_OVERDUE]);

        // 2. Partial payment + overdue (5 days overdue)
        $inv2 = $invoiceService->create($business, $c2, [
            'issue_date' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => true,
            'notes' => 'Clinic consumables & sanitizers batch.',
            'items' => [
                ['description' => 'Medical Grade Disinfectant (5L)', 'quantity' => 30, 'unit_price_kobo' => 18_500_00],
                ['description' => 'Disposable Examination Gloves (Boxes)', 'quantity' => 50, 'unit_price_kobo' => 6_500_00],
            ],
        ]);
        $invoiceService->recordPayment($inv2, [
            'amount_kobo' => 500_000_00,
            'method' => 'bank_transfer',
            'reference' => 'GTB-TRF-998120',
            'payer_name' => 'Arewa MedCare Clinics',
            'paid_at' => now()->subDays(3),
        ], Payment::STATUS_CONFIRMED, $user);

        // 3. Sent invoice with a PENDING transfer proof from customer (awaiting verification!)
        $inv3 = $invoiceService->create($business, $c3, [
            'issue_date' => now()->subDays(6)->toDateString(),
            'due_date' => now()->addDays(1)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 0.0,
            'mark_sent' => true,
            'notes' => 'Hardware & safety gear supply.',
            'items' => [
                ['description' => 'Industrial Safety Helmets (Packs of 10)', 'quantity' => 8, 'unit_price_kobo' => 45_000_00],
                ['description' => 'Heavy-Duty Steel Padlocks', 'quantity' => 40, 'unit_price_kobo' => 4_500_00],
            ],
        ]);
        $invoiceService->recordPayment($inv3, [
            'amount_kobo' => $inv3->net_payable_kobo,
            'method' => 'bank_transfer',
            'reference' => 'OPAY-20261124-7741',
            'payer_name' => 'Balogun Hardware Ventures',
            'notes' => 'Transferred via OPay Business',
            'paid_at' => now()->subHours(2),
        ], Payment::STATUS_PENDING);

        // 4. Paid invoice this month
        $inv4 = $invoiceService->create($business, $c4, [
            'issue_date' => now()->subDays(12)->toDateString(),
            'due_date' => now()->subDays(2)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => true,
            'items' => [
                ['description' => 'Event Chafing Dishes & Warmers Set', 'quantity' => 12, 'unit_price_kobo' => 65_000_00],
            ],
        ]);
        $invoiceService->recordPayment($inv4, [
            'amount_kobo' => $inv4->net_payable_kobo,
            'method' => 'paystack',
            'reference' => 'PSK_884129012',
            'payer_name' => 'Emerald Events & Catering',
            'paid_at' => now()->subDays(2),
        ], Payment::STATUS_CONFIRMED, $user);

        // 5. Draft invoice
        $invoiceService->create($business, $c1, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'vat_rate' => 7.5,
            'wht_rate' => 5.0,
            'mark_sent' => false,
            'notes' => 'December holiday stock pre-order.',
            'items' => [
                ['description' => 'Imported Olive Oil Cartons (12x1L)', 'quantity' => 15, 'unit_price_kobo' => 96_000_00],
            ],
        ]);
    }
}
