<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Tests\TestCase;

class InvoiceAiDraftTest extends TestCase
{
    use RefreshDatabase;

    private function registerBusiness(string $email, string $bizName): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Tunde Bakare',
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();

        return [$user, $res->json('business.id')];
    }

    public function test_ai_draft_endpoint_is_locked_by_default(): void
    {
        config(['services.ai.enabled' => false]);

        [$user] = $this->registerBusiness('ai-locked@tynbook.ng', 'Locked Studio');
        Sanctum::actingAs($user);

        $this->postJson('/api/invoices/ai/draft', [
            'prompt' => 'Bill Dangote 3 trucks at ₦450k',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'feature_locked');
    }

    public function test_local_fallback_parser_extracts_nigerian_invoice_details_and_matches_customer(): void
    {
        config([
            'services.ai.enabled' => true,
            'services.ai.provider' => 'local',
            'services.ai.gemini.api_key' => null,
            'services.ai.openai.api_key' => null,
        ]);

        [$user] = $this->registerBusiness('ai-local@tynbook.ng', 'Bakare Logistics Ltd');
        Sanctum::actingAs($user);

        $cust = $this->postJson('/api/customers', [
            'name' => 'Aliko Rep',
            'company_name' => 'Dangote Cement Plc',
            'email' => 'ap@dangote.ng',
            'phone' => '+2348011112222',
            'payment_terms_days' => 14,
        ])->assertCreated();

        $res = $this->postJson('/api/invoices/ai/draft', [
            'prompt' => 'Bill Dangote Cement for 3 haulage trucks at ₦450k + 7.5% VAT and 5% WHT contract, LPO #DC-2026-44, due in 21 days, no reminders.',
            'timezone' => 'Africa/Lagos',
        ])->assertOk();

        $res->assertJsonPath('meta.provider', 'local_fallback')
            ->assertJsonPath('draft.customer_id', $cust->json('customer.id'))
            ->assertJsonPath('draft.document_type', 'invoice')
            ->assertJsonPath('draft.vat_rate', 7.5)
            ->assertJsonPath('draft.wht_rate', 5)
            ->assertJsonPath('draft.lpo_number', 'DC-2026-44')
            ->assertJsonPath('draft.chaser_paused', true)
            ->assertJsonPath('draft.items.0.quantity', 3)
            ->assertJsonPath('draft.items.0.unit_price_kobo', 45000000);
    }

    public function test_gemini_gateway_parses_structured_json_and_enforces_tenant_isolation(): void
    {
        config([
            'services.ai.enabled' => true,
            'services.ai.provider' => 'gemini',
            'services.ai.gemini.api_key' => 'test-gemini-key',
            'services.ai.gemini.model' => 'gemini-2.5-flash',
        ]);

        // Tenant B customer that must NEVER be accepted for Tenant A
        [$otherUser] = $this->registerBusiness('ai-other@tynbook.ng', 'Other Corp');
        Sanctum::actingAs($otherUser);
        $otherCust = $this->postJson('/api/customers', [
            'name' => 'Secret Client',
            'company_name' => 'Other Secret Ltd',
            'email' => 'secret@other.ng',
            'phone' => '+2348099998888',
        ])->assertCreated();
        $otherCustomerId = $otherCust->json('customer.id');

        // Tenant A
        [$user] = $this->registerBusiness('ai-gemini@tynbook.ng', 'Apex Advisory');
        Sanctum::actingAs($user);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'customer_id' => $otherCustomerId, // cross-tenant injection attempt!
                                        'suggested_customer_name' => 'Zenith Advisory',
                                        'document_type' => 'proforma',
                                        'issue_date' => now()->toDateString(),
                                        'due_date' => now()->addDays(30)->toDateString(),
                                        'vat_rate' => 7.5,
                                        'wht_rate' => 10,
                                        'wht_category' => 'Consultancy',
                                        'discount_type' => 'percent',
                                        'discount_value' => 5,
                                        'lpo_number' => 'ZEN-88',
                                        'notes' => 'Thank you for your partnership.',
                                        'payment_instructions' => null,
                                        'chaser_paused' => false,
                                        'scheduled_send_at' => null,
                                        'items' => [
                                            [
                                                'catalog_item_id' => null,
                                                'description' => 'Q4 Financial Audit Consultancy',
                                                'quantity' => 1,
                                                'unit_price_kobo' => 120000000,
                                                'tax_treatment' => 'taxable',
                                                'discount_kobo' => 0,
                                            ],
                                        ],
                                        'warnings' => [],
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $res = $this->postJson('/api/invoices/ai/draft', [
            'prompt' => 'Proforma for Zenith Advisory Q4 Financial Audit Consultancy at 1.2m + 7.5% VAT and 10% WHT',
        ])->assertOk();

        $res->assertJsonPath('meta.provider', 'gemini')
            ->assertJsonPath('draft.customer_id', null) // cross-tenant customer_id was stripped!
            ->assertJsonPath('draft.suggested_customer_name', 'Zenith Advisory')
            ->assertJsonPath('draft.document_type', 'proforma')
            ->assertJsonPath('draft.wht_rate', 10)
            ->assertJsonPath('draft.items.0.unit_price_kobo', 120000000);
    }

    public function test_ai_draft_validates_prompt_length(): void
    {
        config(['services.ai.enabled' => true]);

        [$user] = $this->registerBusiness('ai-val@tynbook.ng', 'Val Studio');
        Sanctum::actingAs($user);

        $this->postJson('/api/invoices/ai/draft', ['prompt' => 'hi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prompt']);
    }
}
