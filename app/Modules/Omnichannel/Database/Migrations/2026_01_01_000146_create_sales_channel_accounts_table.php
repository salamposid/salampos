<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_channel_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->string('account_name', 150);
            $table->string('external_shop_id', 100)->nullable();
            $table->text('auth_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->dateTime('token_expires_at')->nullable();
            $table->boolean('sync_inventory')->default(true);
            $table->boolean('sync_orders')->default(true);
            $table->boolean('sync_catalog')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'sales_channel_id', 'is_active'], 'idx_sca_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_channel_accounts');
    }
};