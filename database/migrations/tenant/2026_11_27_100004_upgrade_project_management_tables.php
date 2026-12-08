<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('role', 32)->default('member'); // lead | member | viewer
            $table->unsignedBigInteger('hourly_rate_kobo')->default(0);
            $table->timestamps();

            $table->unique(['project_id', 'user_id'], 'tenant_proj_member_unique');
        });

        Schema::create('project_milestones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('title', 160);
            $table->date('due_date')->nullable();
            $table->string('status', 24)->default('open'); // open | completed
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('project_time_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedBigInteger('task_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->decimal('hours', 6, 2);
            $table->date('logged_date');
            $table->boolean('is_billable')->default(true);
            $table->string('description', 255)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'user_id'], 'tenant_proj_time_idx');
        });

        Schema::create('project_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_comments');
        Schema::dropIfExists('project_time_logs');
        Schema::dropIfExists('project_milestones');
        Schema::dropIfExists('project_members');
    }
};
