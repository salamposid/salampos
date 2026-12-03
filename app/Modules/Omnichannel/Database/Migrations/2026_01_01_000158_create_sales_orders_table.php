<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('order_number', 50);
            $table->foreignId('online_store_id')->nullable()->constrained('online_stores')->restrictOnDelete();
            $table->foreignId('sales_channel_account_id')->nullable()->constrained('sales_channel_accounts')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 50)->nullable();
            $table->string('customer_email', 100)->nullable();
            $table->text('shipping_address')->nullable();
            $table->string('shipping_city', 100)->nullable();
            $table->string('shipping_postal_code', 20)->nullable();
            $table->decimal('subtotal', 20, 4)->default(0.0000);
            $table->decimal('discount_amount', 20, 4)->default(0.0000);
            $table->decimal('shipping_cost', 20, 4)->default(0.0000);
            $table->decimal('tax_amount', 20, 4)->default(0.0000);
            $table->decimal('grand_total', 20, 4)->default(0.0000);
            $table->string('payment_method', 50)->nullable();
            $table->string('payment_status', 50)->default('unpaid'); // unpaid, paid, failed, refunded
            $table->string('status', 50)->default('pending'); // pending, confirmed, processing, shipped, delivered, cancelled
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'order_number']);
            $table->index(['tenant_id', 'status', 'created_at'], 'idx_so_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_orders');
    }
};