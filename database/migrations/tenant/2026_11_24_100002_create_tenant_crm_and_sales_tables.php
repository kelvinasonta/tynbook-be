<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('company_name', 160)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('source', 64)->default('direct');
            $table->string('stage', 32)->default('new');
            $table->unsignedBigInteger('estimated_value_kobo')->default(0);
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->timestamp('follow_up_at')->nullable();
            $table->json('tags')->nullable();
            $table->unsignedBigInteger('converted_customer_id')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['stage', 'assigned_to'], 'tenant_leads_stage_idx');
        });

        Schema::create('deals', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 180);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->string('stage', 32)->default('qualification');
            $table->unsignedBigInteger('value_kobo')->default(0);
            $table->unsignedTinyInteger('probability')->default(50);
            $table->date('expected_close_date')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['stage', 'expected_close_date'], 'tenant_deals_stage_idx');
        });

        Schema::create('crm_activities', function (Blueprint $table): void {
            $table->id();
            $table->string('entity_type', 32);
            $table->unsignedBigInteger('entity_id');
            $table->string('activity_type', 32);
            $table->string('subject', 180);
            $table->text('body')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->index(['entity_type', 'entity_id', 'created_at'], 'tenant_crm_act_entity_idx');
        });

        Schema::create('sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_number', 40)->unique();
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('quote_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('subtotal_kobo')->default(0);
            $table->unsignedBigInteger('discount_kobo')->default(0);
            $table->decimal('vat_rate', 5, 2)->default(7.50);
            $table->unsignedBigInteger('vat_kobo')->default(0);
            $table->unsignedBigInteger('total_kobo')->default(0);
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->boolean('stock_deducted')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'customer_id'], 'tenant_sales_order_status_idx');
        });

        Schema::create('sales_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('catalog_item_id')->nullable();
            $table->unsignedBigInteger('inventory_item_id')->nullable();
            $table->string('description', 255);
            $table->decimal('quantity', 12, 2);
            $table->unsignedBigInteger('unit_price_kobo');
            $table->unsignedBigInteger('line_total_kobo');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('deals');
        Schema::dropIfExists('leads');
    }
};
