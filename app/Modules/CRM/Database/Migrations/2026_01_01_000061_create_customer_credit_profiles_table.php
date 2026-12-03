<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_credit_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->decimal('credit_limit', 20, 4)->default(0);
            $table->integer('payment_term_days')->default(0);
            $table->boolean('allow_overdue_sales')->default(false);
            $table->enum('status', ['active', 'suspended', 'revoked'])->default('active');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'customer_id'], 'uq_ccp_customer');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credit_profiles');
    }
};