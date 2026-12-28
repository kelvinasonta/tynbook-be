<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('income_entries')) {
            Schema::table('income_entries', function (Blueprint $table): void {
                $table->index(['customer_id', 'invoice_id'], 'income_entries_customer_invoice_idx');
            });
        }

        if (Schema::hasTable('bank_transactions')) {
            Schema::table('bank_transactions', function (Blueprint $table): void {
                $table->index(['reconciled_type', 'reconciled_id'], 'bank_tx_reconciled_idx');
                $table->index('external_ref', 'bank_tx_external_ref_idx');
            });
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->index(['supplier_id', 'department_id', 'project_id'], 'expenses_supplier_dept_project_idx');
            });
        }

        if (Schema::hasTable('payroll_items')) {
            Schema::table('payroll_items', function (Blueprint $table): void {
                $table->index('user_id', 'payroll_items_user_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('income_entries')) {
            Schema::table('income_entries', function (Blueprint $table): void {
                $table->dropIndex('income_entries_customer_invoice_idx');
            });
        }

        if (Schema::hasTable('bank_transactions')) {
            Schema::table('bank_transactions', function (Blueprint $table): void {
                $table->dropIndex('bank_tx_reconciled_idx');
                $table->dropIndex('bank_tx_external_ref_idx');
            });
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->dropIndex('expenses_supplier_dept_project_idx');
            });
        }

        if (Schema::hasTable('payroll_items')) {
            Schema::table('payroll_items', function (Blueprint $table): void {
                $table->dropIndex('payroll_items_user_idx');
            });
        }
    }
};
