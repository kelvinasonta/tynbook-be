<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'whatsapp_phone')) {
                $table->string('whatsapp_phone', 24)->nullable()->unique()->after('email');
            }
            if (! Schema::hasColumn('users', 'whatsapp_verified_at')) {
                $table->timestamp('whatsapp_verified_at')->nullable()->after('whatsapp_phone');
            }
            if (! Schema::hasColumn('users', 'whatsapp_active_business_id')) {
                $table->foreignId('whatsapp_active_business_id')
                    ->nullable()
                    ->after('whatsapp_verified_at')
                    ->constrained('businesses')
                    ->nullOnDelete();
            }
        });

        if (! Schema::hasTable('whatsapp_verification_otps')) {
            Schema::create('whatsapp_verification_otps', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('phone', 24);
                $table->string('code_hash', 255);
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('expires_at');
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['user_id', 'phone'], 'wa_otp_user_phone_idx');
                $table->index(['expires_at'], 'wa_otp_expires_idx');
            });
        }

        if (! Schema::hasTable('copilot_sessions')) {
            Schema::create('copilot_sessions', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('channel', 24); // web | whatsapp
                $table->string('channel_identifier', 100); // e.g. user:12 or +234803...:phoneNumberId
                $table->string('phone', 24)->nullable();
                $table->string('phone_number_id', 64)->nullable();
                $table->string('actor_type', 24)->default('staff'); // staff | customer
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->string('state', 64)->default('idle');
                $table->string('intent', 64)->nullable();
                $table->json('context_json');
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->unique(['channel', 'channel_identifier', 'actor_type'], 'copilot_sessions_actor_unique');
                $table->index(['phone', 'phone_number_id', 'actor_type'], 'copilot_sessions_wa_idx');
                $table->index(['expires_at'], 'copilot_sessions_expires_idx');
            });
        }

        if (! Schema::hasTable('copilot_messages')) {
            Schema::create('copilot_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('copilot_session_id')->constrained('copilot_sessions')->cascadeOnDelete();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('channel', 24);
                $table->string('role', 24); // user | assistant | system
                $table->text('content');
                $table->json('structured_payload')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['copilot_session_id', 'id'], 'copilot_messages_session_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('copilot_messages');
        Schema::dropIfExists('copilot_sessions');
        Schema::dropIfExists('whatsapp_verification_otps');

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'whatsapp_active_business_id')) {
                $table->dropConstrainedForeignId('whatsapp_active_business_id');
            }
            if (Schema::hasColumn('users', 'whatsapp_verified_at')) {
                $table->dropColumn('whatsapp_verified_at');
            }
            if (Schema::hasColumn('users', 'whatsapp_phone')) {
                $table->dropUnique(['whatsapp_phone']);
                $table->dropColumn('whatsapp_phone');
            }
        });
    }
};
