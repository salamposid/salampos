<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('promotion_type', 50)->default('discount'); // discount, buy_x_get_y, bundle, free_shipping
            $table->string('discount_type', 50)->default('percentage'); // percentage, fixed_amount
            $table->decimal('discount_value', 20, 4)->default(0.0000);
            $table->decimal('min_purchase_amount', 20, 4)->default(0.0000);
            $table->decimal('max_discount_amount', 20, 4)->nullable();
            $table->dateTime('start_at');
            $table->dateTime('end_at');
            $table->json('applicable_channels')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'start_at', 'end_at', 'is_active'], 'idx_promo_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};