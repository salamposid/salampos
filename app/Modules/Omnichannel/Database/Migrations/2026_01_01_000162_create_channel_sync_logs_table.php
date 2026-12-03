<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('sales_channel_account_id')->constrained('sales_channel_accounts')->cascadeOnDelete();
            $table->string('sync_type', 50); // inventory, product, order, price
            $table->string('status', 50); // success, partial, failed
            $table->integer('records_synced')->default(0);
            $table->integer('records_failed')->default(0);
            $table->text('error_details')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['sales_channel_account_id', 'sync_type', 'created_at'], 'idx_csl_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_sync_logs');
    }
};