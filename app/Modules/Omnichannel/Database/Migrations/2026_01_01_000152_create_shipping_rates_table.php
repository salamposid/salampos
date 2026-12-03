<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('shipping_provider_id')->constrained('shipping_providers')->cascadeOnDelete();
            $table->string('origin_city', 100)->nullable();
            $table->string('destination_city', 100)->nullable();
            $table->string('rate_type', 50)->default('per_kg'); // flat, per_kg, per_km
            $table->decimal('base_rate', 20, 4)->default(0.0000);
            $table->decimal('per_kg_rate', 20, 4)->default(0.0000);
            $table->string('estimated_delivery_days', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['shipping_provider_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_rates');
    }
};