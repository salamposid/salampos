<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('online_store_id')->unique()->constrained('online_stores')->cascadeOnDelete();
            $table->decimal('min_order_amount', 20, 4)->default(0.0000);
            $table->boolean('enable_guest_checkout')->default(true);
            $table->integer('stock_reservation_minutes')->default(30);
            $table->json('operating_hours')->nullable();
            $table->boolean('pickup_in_store_enabled')->default(true);
            $table->boolean('delivery_enabled')->default(true);
            $table->string('announcement_bar_text', 255)->nullable();
            $table->boolean('announcement_bar_active')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_settings');
    }
};