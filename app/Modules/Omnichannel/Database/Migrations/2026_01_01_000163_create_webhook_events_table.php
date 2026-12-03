<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('channel_type', 50); // shopee, tokopedia, tiktok, etc.
            $table->string('event_id', 150);
            $table->string('event_type', 100);
            $table->json('payload');
            $table->dateTime('processed_at')->nullable();
            $table->string('status', 50)->default('pending'); // pending, processed, failed, ignored
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->unique(['channel_type', 'event_id'], 'uq_we_channel_event');
            $table->index(['tenant_id', 'status', 'created_at'], 'idx_we_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};