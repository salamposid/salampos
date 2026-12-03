<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('loyalty_program_id')->constrained('loyalty_programs')->cascadeOnDelete();
            $table->decimal('current_points', 15, 4)->default(0);
            $table->decimal('lifetime_points', 15, 4)->default(0);
            $table->decimal('redeemed_points', 15, 4)->default(0);
            $table->timestamps();

            $table->unique(['customer_id', 'loyalty_program_id'], 'uq_loyalty_acc_cust_prog');
            $table->index(['tenant_id', 'customer_id'], 'idx_loyalty_acc_tenant_cust');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_accounts');
    }
};