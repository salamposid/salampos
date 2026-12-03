<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('code', 50)->nullable();
            $table->string('name', 150);
            $table->string('type', 50)->default('percentage'); // percentage, fixed_amount
            $table->string('scope', 50)->default('item'); // item, cart, customer_group
            $table->decimal('value', 20, 4)->default(0.0000);
            $table->decimal('max_discount_amount', 20, 4)->nullable();
            $table->decimal('min_order_amount', 20, 4)->nullable();
            $table->dateTime('start_at')->nullable();
            $table->dateTime('end_at')->nullable();
            $table->boolean('is_stackable')->default(false);
            $table->boolean('requires_approval')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'branch_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_rules');
    }
};