<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_group_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['customer_id', 'customer_group_id'], 'uq_cga_cust_group');
            $table->index(['tenant_id', 'customer_group_id'], 'idx_cga_tenant_group');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_group_assignments');
    }
};