<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('expenses')) {
            $hasEntryType = $schema->hasColumn('expenses', 'entry_type');
            $hasDueDate = $schema->hasColumn('expenses', 'due_date');

            if (! $hasEntryType || ! $hasDueDate) {
                $schema->table('expenses', function (Blueprint $table) use ($hasEntryType, $hasDueDate): void {
                    if (! $hasEntryType) {
                        $table->string('entry_type', 24)->default('expense')->after('expense_number');
                    }
                    if (! $hasDueDate) {
                        $table->date('due_date')->nullable()->after('expense_date');
                    }
                });
            }
        }

        if (! $schema->hasTable('recurring_bills')) {
            $schema->create('recurring_bills', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->nullable()->unique();
                $table->string('title', 180);
                $table->string('category', 80);
                $table->string('vendor_name', 160)->nullable();
                $table->unsignedBigInteger('amount_kobo');
                $table->unsignedBigInteger('tax_kobo')->default(0);
                $table->string('frequency', 24)->default('monthly');
                $table->date('next_run_date');
                $table->timestamp('last_run_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['is_active', 'next_run_date'], 'tenant_rec_bills_active_next_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        $schema->dropIfExists('recurring_bills');

        if ($schema->hasTable('expenses')) {
            if ($schema->hasIndex('expenses', 'tenant_exp_type_status_date_idx')) {
                $schema->table('expenses', function (Blueprint $table): void {
                    $table->dropIndex('tenant_exp_type_status_date_idx');
                });
            }

            $hasDueDate = $schema->hasColumn('expenses', 'due_date');
            $hasEntryType = $schema->hasColumn('expenses', 'entry_type');

            if ($hasDueDate || $hasEntryType) {
                $schema->table('expenses', function (Blueprint $table) use ($hasDueDate, $hasEntryType): void {
                    if ($hasDueDate) {
                        $table->dropColumn('due_date');
                    }
                    if ($hasEntryType) {
                        $table->dropColumn('entry_type');
                    }
                });
            }
        }
    }
};
