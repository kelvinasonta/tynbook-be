<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            if (! Schema::hasColumn('businesses', 'whatsapp_mode')) {
                $table->string('whatsapp_mode', 32)->default('auto')->after('whatsapp_phone_number_id');
            }
            if (! Schema::hasColumn('businesses', 'whatsapp_app_secret')) {
                $table->text('whatsapp_app_secret')->nullable()->after('whatsapp_token');
            }
            if (! Schema::hasColumn('businesses', 'flutterwave_public_key')) {
                $table->string('flutterwave_public_key', 255)->nullable()->after('bachs_webhook_secret');
            }
            if (! Schema::hasColumn('businesses', 'flutterwave_secret_key')) {
                $table->text('flutterwave_secret_key')->nullable()->after('flutterwave_public_key');
            }
            if (! Schema::hasColumn('businesses', 'flutterwave_encryption_key')) {
                $table->text('flutterwave_encryption_key')->nullable()->after('flutterwave_secret_key');
            }
            if (! Schema::hasColumn('businesses', 'flutterwave_webhook_secret')) {
                $table->text('flutterwave_webhook_secret')->nullable()->after('flutterwave_encryption_key');
            }
        });

        if (! Schema::hasTable('whatsapp_phone_routes')) {
            Schema::create('whatsapp_phone_routes', function (Blueprint $table): void {
                $table->id();
                $table->string('phone_number_id', 64)->unique();
                $table->foreignId('business_id')->nullable()->constrained('businesses')->nullOnDelete();
                $table->boolean('is_platform_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['business_id', 'is_active']);
                $table->index(['is_platform_default', 'is_active']);
            });
        }

        if (! Schema::hasTable('whatsapp_webhook_events')) {
            Schema::create('whatsapp_webhook_events', function (Blueprint $table): void {
                $table->id();
                $table->string('wamid', 128);
                $table->enum('event_type', ['message', 'status', 'system'])->default('message');
                $table->string('phone_number_id', 64)->nullable();
                $table->char('payload_hash', 64);
                $table->enum('status', ['received', 'processed', 'failed', 'ignored'])->default('received');
                $table->text('error_message')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->unique(['wamid', 'event_type'], 'wa_webhook_wamid_type_unique');
                $table->index(['created_at']);
            });
        }

        if (! Schema::hasTable('whatsapp_outbound_dispatches')) {
            Schema::create('whatsapp_outbound_dispatches', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('wamid', 128)->nullable()->unique();
                $table->foreignId('business_id')->nullable()->constrained('businesses')->nullOnDelete();
                $table->string('phone_number_id', 64);
                $table->string('recipient_phone', 32);
                $table->enum('dispatch_type', ['copilot', 'chaser', 'owner_brief', 'otp', 'test'])->default('chaser');
                $table->string('related_type', 64)->nullable();
                $table->unsignedBigInteger('related_id')->nullable();
                $table->unsignedBigInteger('chaser_log_id')->nullable();
                $table->enum('meta_status', ['queued', 'sent', 'delivered', 'read', 'failed'])->default('queued');
                $table->string('failed_code', 32)->nullable();
                $table->string('failed_reason', 255)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'chaser_log_id'], 'wa_dispatches_biz_log_idx');
                $table->index(['recipient_phone', 'phone_number_id', 'created_at'], 'wa_dispatches_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_outbound_dispatches');
        Schema::dropIfExists('whatsapp_webhook_events');
        Schema::dropIfExists('whatsapp_phone_routes');

        Schema::table('businesses', function (Blueprint $table): void {
            foreach ([
                'whatsapp_mode',
                'whatsapp_app_secret',
                'flutterwave_public_key',
                'flutterwave_secret_key',
                'flutterwave_encryption_key',
                'flutterwave_webhook_secret',
            ] as $col) {
                if (Schema::hasColumn('businesses', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
