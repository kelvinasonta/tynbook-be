<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, list<array{name: string, columns: list<string>}>>
     */
    private array $indexes = [
        'customers' => [
            ['name' => 'idx_cust_biz_phone', 'columns' => ['business_id', 'phone']],
            ['name' => 'idx_cust_biz_email', 'columns' => ['business_id', 'email']],
            ['name' => 'idx_cust_biz_deleted', 'columns' => ['business_id', 'deleted_at']],
        ],
        'invoices' => [
            ['name' => 'idx_inv_biz_type_issue', 'columns' => ['business_id', 'document_type', 'issue_date']],
            ['name' => 'idx_inv_biz_type_status_due', 'columns' => ['business_id', 'document_type', 'status', 'due_date']],
        ],
        'payments' => [
            ['name' => 'idx_pay_biz_cust_stat_paid', 'columns' => ['business_id', 'customer_id', 'status', 'paid_at']],
            ['name' => 'idx_pay_biz_paid_at', 'columns' => ['business_id', 'paid_at']],
        ],
        'chaser_logs' => [
            ['name' => 'idx_chaser_biz_sent_at', 'columns' => ['business_id', 'sent_at']],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $tableName => $definitions) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($definitions as $def) {
                if (! Schema::hasIndex($tableName, $def['name']) && ! Schema::hasIndex($tableName, $def['columns'])) {
                    Schema::table($tableName, function (Blueprint $table) use ($def): void {
                        $table->index($def['columns'], $def['name']);
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $tableName => $definitions) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($definitions as $def) {
                if (Schema::hasIndex($tableName, $def['name'])) {
                    Schema::table($tableName, function (Blueprint $table) use ($def): void {
                        $table->dropIndex($def['name']);
                    });
                }
            }
        }
    }
};
