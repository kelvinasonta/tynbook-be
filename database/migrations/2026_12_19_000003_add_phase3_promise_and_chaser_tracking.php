<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            if (! Schema::hasColumn('invoices', 'promised_pay_date')) {
                $table->date('promised_pay_date')->nullable()->after('chaser_paused');
            }
            if (! Schema::hasColumn('invoices', 'promised_pay_note')) {
                $table->string('promised_pay_note', 255)->nullable()->after('promised_pay_date');
            }
            if (! Schema::hasColumn('invoices', 'promised_pay_recorded_at')) {
                $table->timestamp('promised_pay_recorded_at')->nullable()->after('promised_pay_note');
            }
            if (! Schema::hasColumn('invoices', 'promise_broken_notified_at')) {
                $table->timestamp('promise_broken_notified_at')->nullable()->after('promised_pay_recorded_at');
            }

            $table->index(['business_id', 'status', 'promised_pay_date'], 'invoices_promise_idx');
        });

        Schema::table('chaser_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('chaser_logs', 'wamid')) {
                $table->string('wamid', 128)->nullable()->after('provider_message_id');
                $table->index(['wamid'], 'chaser_logs_wamid_idx');
            }
            if (! Schema::hasColumn('chaser_logs', 'delivery_status')) {
                $table->string('delivery_status', 32)->default('queued')->after('status');
                $table->index(['business_id', 'delivery_status', 'created_at'], 'chaser_logs_delivery_idx');
            }
            if (! Schema::hasColumn('chaser_logs', 'delivered_at')) {
                $table->timestamp('delivered_at')->nullable()->after('sent_at');
            }
            if (! Schema::hasColumn('chaser_logs', 'read_at')) {
                $table->timestamp('read_at')->nullable()->after('delivered_at');
            }
            if (! Schema::hasColumn('chaser_logs', 'fallback_parent_log_id')) {
                $table->foreignId('fallback_parent_log_id')
                    ->nullable()
                    ->after('chaser_rule_id')
                    ->constrained('chaser_logs')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('chaser_logs', 'is_consolidated_bundle')) {
                $table->boolean('is_consolidated_bundle')->default(false)->after('metadata');
            }
            if (! Schema::hasColumn('chaser_logs', 'bundle_invoice_ids')) {
                $table->json('bundle_invoice_ids')->nullable()->after('is_consolidated_bundle');
            }
        });

        Schema::table('payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('payments', 'proof_document_uuid')) {
                $table->uuid('proof_document_uuid')->nullable()->after('reference');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            if (Schema::hasColumn('payments', 'proof_document_uuid')) {
                $table->dropColumn('proof_document_uuid');
            }
        });

        Schema::table('chaser_logs', function (Blueprint $table): void {
            if (Schema::hasColumn('chaser_logs', 'fallback_parent_log_id')) {
                $table->dropConstrainedForeignId('fallback_parent_log_id');
            }
            $table->dropIndex('chaser_logs_wamid_idx');
            $table->dropIndex('chaser_logs_delivery_idx');
            $table->dropColumn([
                'wamid',
                'delivery_status',
                'delivered_at',
                'read_at',
                'is_consolidated_bundle',
                'bundle_invoice_ids',
            ]);
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex('invoices_promise_idx');
            $table->dropColumn([
                'promised_pay_date',
                'promised_pay_note',
                'promised_pay_recorded_at',
                'promise_broken_notified_at',
            ]);
        });
    }
};
