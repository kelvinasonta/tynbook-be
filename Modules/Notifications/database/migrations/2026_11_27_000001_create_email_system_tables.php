<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->string('slug', 80);
            $table->string('name', 120);
            $table->string('category', 32)->default('transactional'); // system | transactional | reminder
            $table->string('subject', 200);
            $table->text('body_html');
            $table->text('body_text')->nullable();
            $table->json('variables')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'slug'], 'email_templates_biz_slug_unique');
        });

        Schema::create('email_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('template_slug', 80)->index();
            $table->string('recipient_email', 160);
            $table->string('recipient_name', 160)->nullable();
            $table->string('subject', 200);
            $table->string('status', 24)->default('sent'); // queued | sent | failed
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
        Schema::dropIfExists('email_templates');
    }
};
