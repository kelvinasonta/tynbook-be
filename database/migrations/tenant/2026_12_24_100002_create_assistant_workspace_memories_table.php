<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_workspace_memories')) {
            return;
        }

        Schema::create('assistant_workspace_memories', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('category', 40)->default('preference');
            $table->json('value');
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_workspace_memories');
    }
};
