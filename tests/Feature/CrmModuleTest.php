<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Nwidart\Modules\Facades\Module;
use Tests\TestCase;

class CrmModuleTest extends TestCase
{
    use RefreshDatabase;

    private function registerWorkspace(string $email, string $bizName): array
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Owner '.$bizName,
            'email' => $email,
            'password' => 'secret1234',
            'business_name' => $bizName,
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();

        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();
        $business->forceFill([
            'plan' => 'enterprise',
            'subscription_status' => 'active',
        ])->save();

        return [$user, $business->fresh()];
    }

    public function test_crm_leads_deals_activities_overview_metrics_and_detail_hydration(): void
    {
        if (! Module::isEnabled('Crm')) {
            $this->markTestSkipped('Crm module is disabled for MVP.');
        }

        [$owner, $business] = $this->registerWorkspace('crm-suite@tynbook.ng', 'Zuma Supply Ltd');
        Sanctum::actingAs($owner);

        // Enable CRM & Sales Orders on workspace
        $this->putJson('/api/modules', [
            'enabled_modules' => ['crm', 'sales_orders'],
        ])->assertOk();

        // Create two leads (one converts, one stays open with overdue follow-up)
        $lead1Id = $this->postJson('/api/crm/leads', [
            'name' => 'Chidi Okonkwo',
            'company_name' => 'Alpha Haulage Ltd',
            'email' => 'chidi@alphahaulage.ng',
            'phone' => '08030001111',
            'source' => 'referral',
            'stage' => 'qualified',
            'estimated_value_kobo' => 1_000_000_00,
        ])->assertCreated()->json('lead.id');

        $lead2Id = $this->postJson('/api/crm/leads', [
            'name' => 'Amina Bello',
            'company_name' => 'Kano Foods Ltd',
            'stage' => 'contacted',
            'estimated_value_kobo' => 500_000_00,
            'follow_up_at' => now()->subDays(2)->toDateString(),
        ])->assertCreated()->json('lead.id');

        // Edit lead via PATCH
        $this->patchJson("/api/crm/leads/{$lead1Id}", [
            'notes' => 'Requested annual pricing proposal.',
            'stage' => 'proposal',
        ])->assertOk()->assertJsonPath('lead.stage', 'proposal');

        // Convert lead 1 to customer
        $convRes = $this->postJson("/api/crm/leads/{$lead1Id}/convert")->assertCreated();
        $custUuid = $convRes->json('customer.id');
        $this->assertNotNull($custUuid);

        // Duplicate conversion is blocked
        $this->postJson("/api/crm/leads/{$lead1Id}/convert")->assertUnprocessable();

        // Hydrated leads list includes converted_customer_uuid & assigned_user
        $leadsRes = $this->getJson('/api/crm/leads')->assertOk();
        $convertedLead = collect($leadsRes->json('leads'))->firstWhere('id', $lead1Id);
        $this->assertSame($custUuid, $convertedLead['converted_customer_uuid']);
        $this->assertSame($owner->name, $convertedLead['assigned_user']['name']);

        // Create deals: 1 open (50% prob on 2,000,000 NGN), 1 closed_won (3,000,000 NGN), 1 closed_lost (4,000,000 NGN)
        $openDealId = $this->postJson('/api/crm/deals', [
            'title' => 'Fleet Supply Retainer',
            'customer_id' => $custUuid,
            'lead_id' => $lead1Id,
            'stage' => 'proposal',
            'value_kobo' => 2_000_000_00,
            'probability' => 50,
            'expected_close_date' => now()->addDays(14)->toDateString(),
        ])->assertCreated()->json('deal.id');

        $wonDealId = $this->postJson('/api/crm/deals', [
            'title' => 'Starter Depot Rollout',
            'customer_id' => $custUuid,
            'stage' => 'closed_won',
            'value_kobo' => 3_000_000_00,
        ])->assertCreated()->json('deal.id');

        $this->postJson('/api/crm/deals', [
            'title' => 'Lost Tender',
            'stage' => 'closed_lost',
            'value_kobo' => 4_000_000_00,
        ])->assertCreated();

        // Overview computes open pipeline (excluding closed won/lost), weighted forecast, win rate & conversion rate
        $overviewRes = $this->getJson('/api/crm/overview')->assertOk();
        $overviewRes
            ->assertJsonPath('overdue_leads_count', 1)
            ->assertJsonPath('summary.total_leads', 2)
            ->assertJsonPath('summary.converted_leads_count', 1)
            ->assertJsonPath('summary.lead_conversion_rate_pct', 50)
            ->assertJsonPath('summary.open_deals_count', 1)
            ->assertJsonPath('summary.open_deals_pipeline_kobo', 2_000_000_00)
            ->assertJsonPath('summary.weighted_pipeline_kobo', 1_000_000_00)
            ->assertJsonPath('summary.deals_won_kobo', 3_000_000_00)
            ->assertJsonPath('summary.closed_won_count', 1)
            ->assertJsonPath('summary.closed_lost_count', 1)
            ->assertJsonPath('summary.win_rate_pct', 50);

        // Log customer activity using public customer UUID (tests ResolveUuidInputs entity_id resolution)
        $custActId = $this->postJson('/api/crm/activities', [
            'entity_type' => 'customer',
            'entity_id' => $custUuid,
            'activity_type' => 'note',
            'subject' => 'Onboarding kickoff note',
        ])->assertCreated()->json('activity.id');
        $this->assertNotNull($custActId);

        // Log and search activity on open deal
        $actId = $this->postJson('/api/crm/activities', [
            'entity_type' => 'deal',
            'entity_id' => $openDealId,
            'activity_type' => 'call',
            'subject' => 'Follow up on fleet pricing approval',
            'body' => 'Spoke with procurement lead.',
            'due_at' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('activity.id');

        $actList = $this->getJson('/api/crm/activities?search=fleet+pricing')->assertOk();
        $actList->assertJsonCount(1, 'activities')
            ->assertJsonPath('activities.0.id', $actId)
            ->assertJsonPath('activities.0.entity_label', 'Fleet Supply Retainer')
            ->assertJsonPath('activities.0.actor_name', $owner->name);

        // Complete activity
        $this->postJson("/api/crm/activities/{$actId}/complete")
            ->assertOk()
            ->assertJsonPath('activity.id', $actId);

        // Show endpoints return hydrated lead/deal detail + activities
        $this->getJson("/api/crm/leads/{$lead1Id}")
            ->assertOk()
            ->assertJsonPath('lead.id', $lead1Id)
            ->assertJsonCount(1, 'deals');

        $this->getJson("/api/crm/deals/{$openDealId}")
            ->assertOk()
            ->assertJsonPath('deal.id', $openDealId)
            ->assertJsonPath('deal.customer.id', $custUuid)
            ->assertJsonCount(1, 'activities');

        // Delete closed won deal cleanly
        $this->deleteJson("/api/crm/deals/{$wonDealId}")->assertOk();
        // Deleting unconverted lead works, converted lead is blocked
        $this->deleteJson("/api/crm/leads/{$lead1Id}")->assertUnprocessable();
        $this->deleteJson("/api/crm/leads/{$lead2Id}")->assertOk();
    }

    public function test_sales_order_can_be_cancelled_and_blocks_double_or_post_invoice_cancel(): void
    {
        if (! Module::isEnabled('Crm')) {
            $this->markTestSkipped('Crm module is disabled for MVP.');
        }

        [$owner, $business] = $this->registerWorkspace('crm-so@tynbook.ng', 'Delta Traders Ltd');
        Sanctum::actingAs($owner);

        $this->putJson('/api/modules', [
            'enabled_modules' => ['crm', 'sales_orders'],
        ])->assertOk();

        $custId = $this->postJson('/api/customers', [
            'name' => 'Tunde Adeyemi',
            'phone' => '08050002222',
        ])->assertCreated()->json('customer.id');

        $so1Id = $this->postJson('/api/sales-orders', [
            'customer_id' => $custId,
            'order_date' => now()->toDateString(),
            'items' => [[
                'description' => 'Diesel Generator 20kVA',
                'quantity' => 1,
                'unit_price_kobo' => 1_200_000_00,
            ]],
        ])->assertCreated()->json('sales_order.id');

        $this->postJson("/api/sales-orders/{$so1Id}/confirm")
            ->assertOk()
            ->assertJsonPath('sales_order.status', 'confirmed');

        $this->postJson("/api/sales-orders/{$so1Id}/cancel")
            ->assertOk()
            ->assertJsonPath('sales_order.status', 'cancelled')
            ->assertJsonPath('sales_order.stock_reserved', false);

        // Cannot cancel twice or convert cancelled order
        $this->postJson("/api/sales-orders/{$so1Id}/cancel")->assertUnprocessable();
        $this->postJson("/api/sales-orders/{$so1Id}/convert-to-invoice")->assertUnprocessable();
    }
}
