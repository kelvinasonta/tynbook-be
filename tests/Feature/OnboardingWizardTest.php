<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OnboardingWizardTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_guided_onboarding_flow_from_signup_to_first_sent_invoice(): void
    {
        Storage::fake('public');

        // 1. Create business account (NGN default, onboarding incomplete)
        $reg = $this->postJson('/api/auth/register', [
            'name' => 'Tunde Adeyemi',
            'email' => 'tunde@quickstart.ng',
            'password' => 'password123',
            'business_name' => 'QuickStart Supplies Ltd',
        ])->assertCreated();

        $regUser = User::where('uuid', $reg->json('user.id'))->firstOrFail();
        $regUser->markEmailAsVerified();
        $token = $regUser->createToken('spa-token')->plainTextToken;
        $businessId = $reg->json('business.id');
        $businessUuid = $reg->json('business.id');
        $this->assertSame('NGN', $reg->json('business.currency'));
        $this->assertFalse((bool) $reg->json('business.onboarding_completed'));

        $headers = ['Authorization' => "Bearer {$token}"];

        // Initial onboarding checklist status
        $init = $this->withHeaders($headers)
            ->getJson('/api/onboarding')
            ->assertOk();
        $init->assertJsonPath('onboarding_completed', false);
        $init->assertJsonPath('steps.0.completed', true); // account created
        $this->assertGreaterThanOrEqual(2, count($init->json('invoice_templates')));
        $this->assertGreaterThanOrEqual(2, count($init->json('receipt_templates')));

        // 2. Enter business information
        $this->withHeaders($headers)
            ->putJson('/api/onboarding/step', [
                'step' => 'business_info',
                'name' => 'QuickStart Supplies Ltd',
                'industry' => 'Wholesale & Distribution',
                'email' => 'billing@quickstart.ng',
                'phone' => '08091234567',
                'address' => '22 Marina Street, Lagos Island',
                'rc_number' => 'RC 902114',
                'tagline' => 'Fast delivery across Nigeria',
            ])
            ->assertOk()
            ->assertJsonPath('business.industry', 'Wholesale & Distribution');

        // 3. Upload company logo + brand swatch
        $logoFile = UploadedFile::fake()->image('company-logo.png', 240, 240);
        $this->withHeaders($headers)
            ->post("/api/organizations/{$businessUuid}/logo", ['logo' => $logoFile])
            ->assertOk();

        $this->withHeaders($headers)
            ->putJson('/api/onboarding/step', [
                'step' => 'branding',
                'brand_color' => '#065F46',
                'accent_color' => '#34D399',
            ])
            ->assertOk();

        // 4. Configure currency (NGN default or customized) & tax settings
        $this->withHeaders($headers)
            ->putJson('/api/onboarding/step', [
                'step' => 'currency_tax',
                'currency' => 'NGN',
                'vat_registered' => true,
                'default_vat_rate' => 7.5,
                'wht_agent' => true,
                'default_wht_rate' => 5.0,
                'tin' => '45120934-0001',
                'tax_office' => 'Lagos Island MSTO',
                'invoice_prefix' => 'QKS',
            ])
            ->assertOk()
            ->assertJsonPath('business.currency', 'NGN')
            ->assertJsonPath('business.invoice_prefix', 'QKS');

        // 5. Add bank / payment details
        $this->withHeaders($headers)
            ->putJson('/api/onboarding/step', [
                'step' => 'banking',
                'bank_name' => 'GTBank',
                'account_number' => '0123456789',
                'account_name' => 'QuickStart Supplies Ltd',
                'paystack_payment_link' => 'https://paystack.com/pay/quickstart-supplies',
            ])
            ->assertOk()
            ->assertJsonPath('business.bank_name', 'GTBank');

        // 6. Select default invoice and receipt templates
        $invTplId = $init->json('invoice_templates.1.id');
        $recTplId = $init->json('receipt_templates.1.id');
        $invTplIntId = \Modules\Invoicing\Models\DocumentTemplate::where('uuid', $invTplId)->value('id');
        $recTplIntId = \Modules\Invoicing\Models\DocumentTemplate::where('uuid', $recTplId)->value('id');
        $this->withHeaders($headers)
            ->putJson('/api/onboarding/step', [
                'step' => 'templates',
                'invoice_template_id' => $invTplIntId,
                'receipt_template_id' => $recTplIntId,
                'brand_color' => '#065F46',
            ])
            ->assertOk();

        // 7. Invite employee (Growth+ multi-seat workspace)
        User::where('uuid', $reg->json('user.id'))->firstOrFail()->forceFill([
            'plan' => 'growth',
            'subscription_status' => 'active',
        ])->save();
        Business::where('uuid', $businessId)->firstOrFail()->forceFill([
            'plan' => 'growth',
            'subscription_status' => 'active',
        ])->save();

        $this->withHeaders($headers)
            ->postJson('/api/team/invitations', [
                'name' => 'Ngozi Accountant',
                'email' => 'ngozi@quickstart.ng',
                'role' => 'accountant',
            ])
            ->assertCreated();

        // 8. Add first customer
        $customerRes = $this->withHeaders($headers)
            ->postJson('/api/customers', [
                'name' => 'Emeka Obi',
                'company_name' => 'Obi Retail Hub',
                'email' => 'accounts@obiretail.ng',
                'phone' => '08031112222',
                'payment_terms_days' => 14,
            ])
            ->assertCreated();
        $customerId = $customerRes->json('customer.id');

        // 9. Create & send first invoice
        $invRes = $this->withHeaders($headers)
            ->postJson('/api/invoices', [
                'customer_id' => $customerId,
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(14)->toDateString(),
                'vat_rate' => 7.5,
                'wht_rate' => 5.0,
                'template_id' => $invTplId,
                'items' => [
                    [
                        'description' => 'Monthly Supply Retainer',
                        'quantity' => 1,
                        'unit_price_kobo' => 100_000_00,
                    ],
                ],
            ])
            ->assertCreated();
        $invoiceId = $invRes->json('invoice.id');

        $this->withHeaders($headers)
            ->postJson("/api/invoices/{$invoiceId}/send", ['channel' => 'email'])
            ->assertOk()
            ->assertJsonPath('invoice.status', 'sent');

        // Mark onboarding complete & verify 100% progress
        $done = $this->withHeaders($headers)
            ->postJson('/api/onboarding/complete')
            ->assertOk();

        $done->assertJsonPath('onboarding_completed', true);
        $done->assertJsonPath('completion_percent', 100);
        $done->assertJsonPath('completed_steps_count', 9);
        $done->assertJsonPath('total_steps_count', 9);
    }

    public function test_staff_user_cannot_modify_onboarding_settings(): void
    {
        $owner = $this->postJson('/api/auth/register', [
            'name' => 'Owner User',
            'email' => 'owner@guard.ng',
            'password' => 'password123',
            'business_name' => 'Guard Business Ltd',
        ])->assertCreated();

        $ownerUser = User::where('uuid', $owner->json('user.id'))->firstOrFail();
        $ownerUser->markEmailAsVerified();
        $ownerUser->forceFill([
            'plan' => 'growth',
            'subscription_status' => 'active',
        ])->save();
        $ownerToken = $ownerUser->createToken('spa-token')->plainTextToken;
        Business::where('uuid', $owner->json('business.id'))->firstOrFail()->forceFill([
            'plan' => 'growth',
            'subscription_status' => 'active',
        ])->save();

        $this->withHeaders(['Authorization' => "Bearer {$ownerToken}"])
            ->postJson('/api/team/invite', [
                'name' => 'Junior Staff',
                'email' => 'staff@guard.ng',
                'role' => 'staff',
            ])
            ->assertCreated();

        $staff = User::where('email', 'staff@guard.ng')->firstOrFail();
        Sanctum::actingAs($staff);

        $this->putJson('/api/onboarding/step', [
            'step' => 'banking',
            'bank_name' => 'Fake Bank',
            'account_number' => '9999999999',
            'account_name' => 'Unauthorized',
        ])->assertForbidden();
    }
}
