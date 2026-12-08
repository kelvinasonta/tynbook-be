<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 32)->unique();
            $table->unsignedBigInteger('manager_id')->nullable();
            $table->string('description', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('job_title', 120)->nullable();
            $table->string('employee_code', 40)->nullable();
            $table->string('employment_type', 32)->default('full_time');
            $table->string('phone', 40)->nullable();
            $table->date('joined_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('code', 40)->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('status', 24)->default('active');
            $table->unsignedBigInteger('budget_kobo')->default(0);
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('status', 24)->default('todo');
            $table->string('priority', 16)->default('medium');
            $table->date('due_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['assignee_id', 'status', 'due_date'], 'tenant_tasks_assign_idx');
        });

        Schema::create('approval_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type', 48);
            $table->unsignedBigInteger('subject_id');
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('amount_kobo')->default(0);
            $table->string('status', 24)->default('pending');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'reviewer_id'], 'tenant_approvals_status_idx');
        });

        Schema::create('announcements', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 160);
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->unsignedBigInteger('author_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('internal_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('entity_type', 48);
            $table->unsignedBigInteger('entity_id');
            $table->text('body');
            $table->unsignedBigInteger('author_id');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['entity_type', 'entity_id'], 'tenant_notes_entity_idx');
        });

        Schema::create('company_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 180);
            $table->string('folder', 64)->default('general');
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('storage_path', 500);
            $table->string('entity_type', 48)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['folder', 'entity_type', 'entity_id'], 'tenant_docs_folder_idx');
        });

        Schema::create('workflow_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('trigger_event', 64);
            $table->json('conditions')->nullable();
            $table->json('actions');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('executions_count')->default(0);
            $table->timestamp('last_triggered_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['trigger_event', 'is_active'], 'tenant_wf_trigger_idx');
        });

        Schema::create('workflow_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workflow_rule_id')->constrained('workflow_rules')->cascadeOnDelete();
            $table->string('trigger_event', 64);
            $table->string('subject_type', 48)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('status', 24)->default('executed');
            $table->text('summary')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('executed_at');
            $table->timestamps();

            $table->index(['workflow_rule_id', 'executed_at'], 'tenant_wf_logs_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_logs');
        Schema::dropIfExists('workflow_rules');
        Schema::dropIfExists('company_documents');
        Schema::dropIfExists('internal_notes');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('employee_profiles');
        Schema::dropIfExists('departments');
    }
};
