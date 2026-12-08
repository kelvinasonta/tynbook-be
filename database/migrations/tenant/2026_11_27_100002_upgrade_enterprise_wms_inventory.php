<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('default_costing_method', 16)->default('wac'); // wac | fifo
            $table->string('oversell_policy', 16)->default('block'); // block | warn
            $table->boolean('require_po_approval')->default(false);
            $table->boolean('auto_reserve_on_order_confirm')->default(true);
            $table->timestamps();
        });

        Schema::create('inventory_uoms', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name', 64);
            $table->timestamps();
        });

        Schema::table('inventory_items', function (Blueprint $table): void {
            $table->string('barcode', 64)->nullable()->after('sku');
            $table->string('category', 80)->nullable()->after('name');
            $table->string('tracking_mode', 16)->default('none')->after('unit'); // none | lot | serial
            $table->string('costing_method', 16)->nullable()->after('tracking_mode'); // null=inherit | wac | fifo
            $table->boolean('is_kit')->default(false)->after('costing_method');
            $table->string('abc_class', 1)->nullable()->after('is_kit'); // A | B | C
            $table->unsignedInteger('weight_grams')->default(0)->after('abc_class');
            $table->unsignedBigInteger('preferred_supplier_id')->nullable()->after('weight_grams');
            $table->decimal('safety_stock', 12, 2)->default(0)->after('reorder_level');
            $table->unsignedInteger('lead_time_days')->default(0)->after('safety_stock');
            $table->unsignedBigInteger('base_uom_id')->nullable()->after('lead_time_days');

            $table->index('barcode', 'tenant_inv_barcode_idx');
            $table->index('category', 'tenant_inv_category_idx');
        });

        Schema::create('inventory_uom_conversions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_item_id')->nullable();
            $table->foreignId('from_uom_id')->constrained('inventory_uoms')->cascadeOnDelete();
            $table->foreignId('to_uom_id')->constrained('inventory_uoms')->cascadeOnDelete();
            $table->decimal('multiplier', 12, 4);
            $table->timestamps();
        });

        Schema::create('inventory_kit_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kit_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('component_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->timestamps();

            $table->unique(['kit_item_id', 'component_item_id'], 'tenant_kit_component_unique');
        });

        Schema::create('warehouse_bins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 80);
            $table->string('aisle', 32)->nullable();
            $table->string('rack', 32)->nullable();
            $table->string('shelf', 32)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code'], 'tenant_wh_bin_unique');
        });

        Schema::create('inventory_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->unsignedBigInteger('bin_id')->nullable();
            $table->decimal('quantity_on_hand', 12, 2)->default(0);
            $table->decimal('quantity_committed', 12, 2)->default(0);
            $table->decimal('quantity_incoming', 12, 2)->default(0);
            $table->decimal('reorder_point', 12, 2)->nullable();
            $table->decimal('safety_stock', 12, 2)->nullable();
            $table->unsignedBigInteger('average_cost_kobo')->default(0);
            $table->timestamps();

            $table->index(['inventory_item_id', 'warehouse_id'], 'tenant_inv_bal_item_wh_idx');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('bin_id')->nullable()->after('warehouse_id');
            $table->unsignedBigInteger('lot_id')->nullable()->after('bin_id');
            $table->bigInteger('total_cost_kobo')->default(0)->after('unit_cost_kobo');
            $table->string('reason_code', 32)->nullable()->after('reason');
        });

        Schema::create('inventory_cost_layers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->string('source_type', 48);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('quantity_initial', 12, 2);
            $table->decimal('quantity_remaining', 12, 2);
            $table->unsignedBigInteger('unit_cost_kobo');
            $table->unsignedBigInteger('landed_cost_per_unit_kobo')->default(0);
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();

            $table->index(['inventory_item_id', 'warehouse_id', 'quantity_remaining'], 'tenant_cost_layer_fifo_idx');
        });

        Schema::create('inventory_lots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->unsignedBigInteger('bin_id')->nullable();
            $table->string('lot_number', 64);
            $table->decimal('quantity_on_hand', 12, 2)->default(0);
            $table->decimal('quantity_committed', 12, 2)->default(0);
            $table->date('manufactured_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->unsignedBigInteger('unit_cost_kobo')->default(0);
            $table->timestamps();

            $table->unique(['inventory_item_id', 'warehouse_id', 'lot_number'], 'tenant_inv_lot_unique');
            $table->index('expires_at', 'tenant_inv_lot_exp_idx');
        });

        Schema::create('inventory_serials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->unsignedBigInteger('lot_id')->nullable();
            $table->string('serial_number', 80)->unique();
            $table->string('status', 24)->default('in_stock'); // in_stock | reserved | shipped | returned | damaged
            $table->unsignedBigInteger('unit_cost_kobo')->default(0);
            $table->string('reference_type', 48)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->timestamps();

            $table->index(['inventory_item_id', 'warehouse_id', 'status'], 'tenant_inv_serial_status_idx');
        });

        Schema::create('stock_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('transfer_number', 40)->unique();
            $table->foreignId('from_warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->foreignId('to_warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->string('status', 24)->default('draft'); // draft | in_transit | partially_received | received | cancelled
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfer_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('quantity_requested', 12, 2);
            $table->decimal('quantity_dispatched', 12, 2)->default(0);
            $table->decimal('quantity_received', 12, 2)->default(0);
            $table->unsignedBigInteger('unit_cost_kobo')->default(0);
            $table->string('lot_number', 64)->nullable();
            $table->timestamps();
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('approved_by')->nullable()->after('created_by');
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->timestamp('sent_at')->nullable()->after('approved_at');
            $table->unsignedBigInteger('bill_id')->nullable()->after('expense_id');
            $table->string('three_way_match_status', 24)->default('pending')->after('bill_id'); // pending | matched | variance | waived
            $table->unsignedBigInteger('landed_cost_total_kobo')->default(0)->after('total_kobo');
        });

        Schema::table('purchase_order_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('inventory_item_id')->nullable()->change();
            $table->string('line_type', 16)->default('inventory')->after('purchase_order_id'); // inventory | service
            $table->unsignedInteger('weight_grams')->default(0)->after('line_total_kobo');
        });

        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('grn_number', 40)->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->unsignedBigInteger('landed_cost_kobo')->default(0);
            $table->string('landed_cost_method', 16)->default('value'); // value | quantity | weight
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('goods_receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained('purchase_order_items')->cascadeOnDelete();
            $table->unsignedBigInteger('inventory_item_id')->nullable();
            $table->decimal('quantity_received', 12, 2);
            $table->unsignedBigInteger('unit_cost_kobo');
            $table->unsignedBigInteger('landed_cost_allocated_kobo')->default(0);
            $table->string('lot_number', 64)->nullable();
            $table->date('expires_at')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->timestamps();
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->boolean('stock_reserved')->default(false)->after('stock_deducted');
        });

        Schema::create('delivery_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('delivery_number', 40)->unique();
            $table->unsignedBigInteger('sales_order_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->string('status', 24)->default('picking'); // picking | packed | shipped | delivered
            $table->timestamp('picked_at')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('carrier', 80)->nullable();
            $table->string('tracking_number', 80)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_note_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_note_id')->constrained('delivery_notes')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->unsignedBigInteger('cogs_kobo')->default(0);
            $table->unsignedBigInteger('lot_id')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_returns', function (Blueprint $table): void {
            $table->id();
            $table->string('rma_number', 40)->unique();
            $table->unsignedBigInteger('sales_order_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->string('status', 24)->default('received'); // pending | received | closed
            $table->string('reason', 255)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->string('disposition', 24)->default('restock'); // restock | damaged
            $table->unsignedBigInteger('unit_cost_kobo')->default(0);
            $table->timestamps();
        });

        Schema::create('stock_counts', function (Blueprint $table): void {
            $table->id();
            $table->string('count_number', 40)->unique();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->string('scope', 24)->default('full'); // full | category | abc
            $table->string('scope_value', 80)->nullable();
            $table->boolean('blind_mode')->default(true);
            $table->string('status', 24)->default('in_progress'); // in_progress | pending_approval | approved | rejected
            $table->unsignedBigInteger('started_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_count_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_count_id')->constrained('stock_counts')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('system_quantity', 12, 2);
            $table->decimal('counted_quantity', 12, 2)->nullable();
            $table->decimal('variance', 12, 2)->default(0);
            $table->unsignedBigInteger('unit_cost_kobo')->default(0);
            $table->string('reason_code', 32)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
        Schema::dropIfExists('delivery_note_items');
        Schema::dropIfExists('delivery_notes');
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropColumn('stock_reserved');
        });
        Schema::dropIfExists('goods_receipt_items');
        Schema::dropIfExists('goods_receipts');
        Schema::table('purchase_order_items', function (Blueprint $table): void {
            $table->dropColumn(['line_type', 'weight_grams']);
        });
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropColumn([
                'approved_by',
                'approved_at',
                'sent_at',
                'bill_id',
                'three_way_match_status',
                'landed_cost_total_kobo',
            ]);
        });
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('inventory_serials');
        Schema::dropIfExists('inventory_lots');
        Schema::dropIfExists('inventory_cost_layers');
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropColumn(['bin_id', 'lot_id', 'total_cost_kobo', 'reason_code']);
        });
        Schema::dropIfExists('inventory_balances');
        Schema::dropIfExists('warehouse_bins');
        Schema::dropIfExists('inventory_kit_components');
        Schema::dropIfExists('inventory_uom_conversions');
        Schema::table('inventory_items', function (Blueprint $table): void {
            $table->dropIndex('tenant_inv_barcode_idx');
            $table->dropIndex('tenant_inv_category_idx');
            $table->dropColumn([
                'barcode',
                'category',
                'tracking_mode',
                'costing_method',
                'is_kit',
                'abc_class',
                'weight_grams',
                'preferred_supplier_id',
                'safety_stock',
                'lead_time_days',
                'base_uom_id',
            ]);
        });
        Schema::dropIfExists('inventory_uoms');
        Schema::dropIfExists('inventory_settings');
    }
};
