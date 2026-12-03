<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('order_fulfillment_id')->unique()->constrained('order_fulfillments')->cascadeOnDelete();
            $table->foreignId('shipping_provider_id')->constrained('shipping_providers')->restrictOnDelete();
            $table->string('waybill_number', 100);
            $table->decimal('shipping_cost_actual', 20, 4)->default(0.0000);
            $table->string('status', 50)->default('manifested'); // manifested, in_transit, delivered, returned, lost
            $table->dateTime('shipped_date')->nullable();
            $table->dateTime('delivered_date')->nullable();
            $table->string('receiver_name', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'waybill_number']);
            $table->index(['shipping_provider_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};