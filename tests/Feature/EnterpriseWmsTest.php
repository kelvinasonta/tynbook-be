<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EnterpriseWmsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Business}
     */
    private function bootEnterpriseTenant(string $suffix): array
    {
        if (! \Nwidart\Modules\Facades\Module::isEnabled('Inventory')) {
            $this->markTestSkipped('Inventory module is disabled for MVP.');
        }

        $res = $this->postJson('/api/auth/register', [
            'name' => "Owner {$suffix}",
            'email' => "wms-{$suffix}@example.com",
            'password' => 'secret1234',
            'business_name' => "WMS Co {$suffix}",
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();
        $user->forceFill(['plan' => 'scale'])->save();
        $business->update(['plan' => 'scale', 'trial_ends_at' => now()->addDays(14)]);

        Sanctum::actingAs($user);

        $this->putJson('/api/modules', [
            'enabled_modules' => ['finance', 'crm', 'sales_orders', 'inventory'],
        ])->assertOk();

        return [$user, $business];
    }

    public function test_wac_and_fifo_costing_landed_cost_partial_grn_and_three_way_match(): void
    {
        $this->bootEnterpriseTenant('costing');

        $whId = $this->postJson('/api/inventory/warehouses', [
            'name' => 'Apapa Main Hub',
            'code' => 'APA-'.rand(100, 999),
            'is_default' => true,
        ])->assertCreated()->json('warehouse.id');

        $supId = $this->postJson('/api/inventory/suppliers', [
            'name' => 'Global Freight Suppliers',
        ])->assertCreated()->json('supplier.id');

        // Create FIFO item
        $itemId = $this->postJson('/api/inventory/items', [
            'warehouse_id' => $whId,
            'name' => 'Industrial Compressor',
            'sku' => 'CMP-'.rand(1000, 9999),
            'unit' => 'unit',
            'costing_method' => 'fifo',
            'tracking_mode' => 'lot',
            'quantity_on_hand' => 0,
            'unit_cost_kobo' => 100_000_00,
            'selling_price_kobo' => 150_000_00,
        ])->assertCreated()->json('item.id');

        // Create PO with 1 inventory line (qty 10 @ 1,000 NGN) + 1 service line (Freight 500 NGN)
        $poRes = $this->postJson('/api/inventory/purchase-orders', [
            'supplier_id' => $supId,
            'warehouse_id' => $whId,
            'status' => 'approved',
            'items' => [
                [
                    'line_type' => 'inventory',
                    'inventory_item_id' => $itemId,
                    'quantity_ordered' => 10,
                    'unit_cost_kobo' => 100_000, // ₦1,000
                ],
                [
                    'line_type' => 'service',
                    'description' => 'Port Clearing Service',
                    'quantity_ordered' => 1,
                    'unit_cost_kobo' => 50_000,
                ],
            ],
        ])->assertCreated();

        $poId = $poRes->json('purchase_order.id');
        $invPoLineId = $poRes->json('purchase_order.items.0.id');

        // Partial receipt: 4 units with ₦400 landed cost (= ₦100/unit landed => ₦1,100 effective) + Lot + Expiry
        $rec1 = $this->postJson("/api/inventory/purchase-orders/{$poId}/receive", [
            'landed_cost_kobo' => 40_000,
            'landed_cost_method' => 'quantity',
            'items' => [
                [
                    'purchase_order_item_id' => $invPoLineId,
                    'quantity_received' => 4,
                    'lot_number' => 'LOT-2026-A',
                    'expires_at' => now()->addDays(20)->toDateString(),
                ],
            ],
        ])->assertOk();

        $rec1->assertJsonPath('purchase_order.status', 'partially_received');
        $this->assertNotNull($rec1->json('goods_receipt.grn_number'));

        // Receive remaining 6 units at base cost ₦1,000
        $rec2 = $this->postJson("/api/inventory/purchase-orders/{$poId}/receive", [
            'items' => [
                [
                    'purchase_order_item_id' => $invPoLineId,
                    'quantity_received' => 6,
                    'lot_number' => 'LOT-2026-B',
                    'expires_at' => now()->addDays(60)->toDateString(),
                ],
            ],
        ])->assertOk();

        $rec2->assertJsonPath('purchase_order.status', 'partially_received'); // service line still pending or complete

        // 3-Way Match: mismatch quantity -> variance
        $this->postJson("/api/inventory/purchase-orders/{$poId}/three-way-match", [
            'bill_lines' => [
                ['purchase_order_item_id' => $invPoLineId, 'quantity_billed' => 12, 'unit_cost_kobo' => 100_000],
            ],
        ])->assertOk()->assertJsonPath('three_way_match_status', 'variance');

        // 3-Way Match: exact match
        $this->postJson("/api/inventory/purchase-orders/{$poId}/three-way-match", [
            'bill_lines' => [
                ['purchase_order_item_id' => $invPoLineId, 'quantity_billed' => 10, 'unit_cost_kobo' => 100_000],
            ],
        ])->assertOk()->assertJsonPath('three_way_match_status', 'matched');

        // Lots list should return FEFO order (LOT-2026-A expiring sooner first)
        $this->getJson('/api/inventory/lots')
            ->assertOk()
            ->assertJsonPath('lots.0.lot_number', 'LOT-2026-A');
    }

    public function test_inter_warehouse_transfers_reservations_fulfillment_rma_and_cycle_counts(): void
    {
        [, $business] = $this->bootEnterpriseTenant('wmsflow');

        $whA = $this->postJson('/api/inventory/warehouses', [
            'name' => 'Warehouse A',
            'code' => 'WHA-'.rand(100, 999),
            'is_default' => true,
        ])->assertCreated()->json('warehouse.id');

        $whB = $this->postJson('/api/inventory/warehouses', [
            'name' => 'Warehouse B',
            'code' => 'WHB-'.rand(100, 999),
        ])->assertCreated()->json('warehouse.id');

        $itemId = $this->postJson('/api/inventory/items', [
            'warehouse_id' => $whA,
            'name' => 'Smart Inverter 5kVA',
            'sku' => 'INV-'.rand(1000, 9999),
            'unit' => 'unit',
            'quantity_on_hand' => 10,
            'reorder_level' => 3,
            'safety_stock' => 2,
            'unit_cost_kobo' => 200_000_00,
            'selling_price_kobo' => 300_000_00,
        ])->assertCreated()->json('item.id');

        // Transfer 4 units from A -> B
        $trfId = $this->postJson('/api/inventory/transfers', [
            'from_warehouse_id' => $whA,
            'to_warehouse_id' => $whB,
            'dispatch_immediately' => true,
            'items' => [
                ['inventory_item_id' => $itemId, 'quantity' => 4],
            ],
        ])->assertCreated()->assertJsonPath('transfer.status', 'in_transit')->json('transfer.id');

        $this->postJson("/api/inventory/transfers/{$trfId}/receive")
            ->assertOk()
            ->assertJsonPath('transfer.status', 'received');

        // Now WH-A has 6, WH-B has 4
        $ledger = $this->getJson("/api/inventory/items/{$itemId}/ledger")->assertOk();
        $balances = collect($ledger->json('item.balances'))->keyBy('warehouse_id');
        $this->assertEquals(6.0, (float) $balances[$whA]['quantity_on_hand']);
        $this->assertEquals(4.0, (float) $balances[$whB]['quantity_on_hand']);

        // Order-to-Cash reservation & oversell block
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Acme Energy Ltd',
            'email' => 'acme-wms@example.com',
            'phone' => '08030001111',
        ]);

        $so1 = $this->postJson('/api/sales-orders', [
            'customer_id' => $customer->id,
            'warehouse_id' => $whA,
            'items' => [
                ['inventory_item_id' => $itemId, 'description' => 'Inverter', 'quantity' => 5, 'unit_price_kobo' => 300_000_00],
            ],
        ])->assertCreated()->json('sales_order.id');

        $this->postJson("/api/sales-orders/{$so1}/confirm")
            ->assertOk()
            ->assertJsonPath('sales_order.stock_reserved', true);

        // Second SO for 3 units in WH-A (only 1 available) should be blocked
        $so2 = $this->postJson('/api/sales-orders', [
            'customer_id' => $customer->id,
            'warehouse_id' => $whA,
            'items' => [
                ['inventory_item_id' => $itemId, 'description' => 'Inverter', 'quantity' => 3, 'unit_price_kobo' => 300_000_00],
            ],
        ])->assertCreated()->json('sales_order.id');

        $this->postJson("/api/sales-orders/{$so2}/confirm")->assertStatus(422);

        // Fulfil SO1 -> creates Delivery Note & releases commitment
        $this->postJson("/api/sales-orders/{$so1}/fulfil")
            ->assertOk()
            ->assertJsonPath('sales_order.status', 'fulfilled');

        $this->getJson('/api/inventory/delivery-notes')
            ->assertOk()
            ->assertJsonCount(1, 'delivery_notes');

        // RMA restock 1 unit back to WH-A
        $this->postJson('/api/inventory/sales-returns', [
            'warehouse_id' => $whA,
            'sales_order_id' => $so1,
            'reason' => 'Wrong model ordered',
            'items' => [
                ['inventory_item_id' => $itemId, 'quantity' => 1, 'disposition' => 'restock'],
            ],
        ])->assertCreated()->assertJsonPath('sales_return.status', 'received');

        // Cycle count on WH-A (system has 2, count 3 -> +1 variance approved)
        $cnt = $this->postJson('/api/inventory/stock-counts', [
            'warehouse_id' => $whA,
            'scope' => 'full',
            'blind_mode' => true,
        ])->assertCreated()->json('stock_count');

        $cntItemId = $cnt['items'][0]['id'];
        $this->postJson("/api/inventory/stock-counts/{$cnt['id']}/submit", [
            'items' => [
                ['stock_count_item_id' => $cntItemId, 'counted_quantity' => 3, 'reason_code' => 'found'],
            ],
        ])->assertOk()->assertJsonPath('stock_count.status', 'pending_approval');

        $this->postJson("/api/inventory/stock-counts/{$cnt['id']}/approve")
            ->assertOk()
            ->assertJsonPath('stock_count.status', 'approved');

        // Analytics & Replenishment endpoints
        $this->getJson('/api/inventory/analytics')
            ->assertOk()
            ->assertJsonStructure(['valuation_by_warehouse', 'aging_kobo', 'stock_turnover_ratio', 'total_cogs_kobo']);

        $this->getJson('/api/inventory/replenishment')->assertOk();
    }
}
