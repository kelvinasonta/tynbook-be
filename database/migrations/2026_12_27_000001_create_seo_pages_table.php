<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_pages', function (Blueprint $table): void {
            $table->id();
            $table->string('route_key', 160)->unique();
            $table->string('page_label', 120);
            $table->string('meta_title', 120);
            $table->string('meta_description', 320);
            $table->json('meta_keywords')->nullable();
            $table->string('canonical_path', 255)->nullable();
            $table->string('og_title', 120)->nullable();
            $table->string('og_description', 320)->nullable();
            $table->string('og_image_url', 500)->nullable();
            $table->string('og_type', 32)->default('website');
            $table->string('twitter_card', 32)->default('summary_large_image');
            $table->string('robots', 64)->default('index, follow');
            $table->json('structured_data_json')->nullable();
            $table->boolean('include_in_sitemap')->default(true);
            $table->decimal('sitemap_priority', 2, 1)->default(0.7);
            $table->string('sitemap_changefreq', 16)->default('weekly');
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'include_in_sitemap']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_pages');
    }
};
