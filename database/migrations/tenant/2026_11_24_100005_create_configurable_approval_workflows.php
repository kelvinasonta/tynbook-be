<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_policies')) {
            Schema::create('approval_policies', function (Blueprint $table): void {
                $table->id();
                $table->string('action_key', 64)->unique();
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(false);
                $table->unsignedBigInteger('min_amount_kobo')->default(0);
                $table->boolean('require_maker_checker')->default(true);
                $table->json('stages');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('approval_requests') && ! Schema::hasColumn('approval_requests', 'policy_id')) {
            Schema::table('approval_requests', function (Blueprint $table): void {
                $table->unsignedBigInteger('policy_id')->nullable()->after('id');
                $table->string('action_key', 64)->nullable()->after('policy_id');
                $table->unsignedSmallInteger('current_step_order')->default(1)->after('status');
                $table->unsignedSmallInteger('total_steps')->default(1)->after('current_step_order');
                $table->timestamp('approved_at')->nullable()->after('reviewed_at');
                $table->json('metadata')->nullable()->after('approved_at');

                $table->index(['action_key', 'subject_type', 'subject_id'], 'tenant_approvals_action_subj_idx');
            });
        }

        if (! Schema::hasTable('approval_steps')) {
            Schema::create('approval_steps', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('approval_request_id')
                    ->constrained('approval_requests')
                    ->cascadeOnDelete();
                $table->unsignedSmallInteger('step_order');
                $table->string('label', 120);
                $table->string('required_role_slug', 80)->nullable();
                $table->unsignedBigInteger('required_user_id')->nullable();
                $table->string('status', 24)->default('pending'); // waiting, pending, approved, rejected
                $table->unsignedBigInteger('acted_by')->nullable();
                $table->text('decision_note')->nullable();
                $table->timestamp('acted_at')->nullable();
                $table->timestamps();

                $table->index(['approval_request_id', 'step_order'], 'tenant_approval_steps_order_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_steps');
        if (Schema::hasTable('approval_requests') && Schema::hasColumn('approval_requests', 'policy_id')) {
            Schema::table('approval_requests', function (Blueprint $table): void {
                $table->dropIndex('tenant_approvals_action_subj_idx');
                $table->dropColumn([
                    'policy_id',
                    'action_key',
                    'current_step_order',
                    'total_steps',
                    'approved_at',
                    'metadata',
                ]);
            });
        }
        Schema::dropIfExists('approval_policies');
    }
};
