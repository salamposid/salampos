<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('email', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('password', 255);
            $table->dateTime('email_verified_at')->nullable();
            $table->enum('status', ['active', 'blocked'])->default('active');
            $table->dateTime('last_login_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'customer_id'], 'uq_cust_acc_customer');
            $table->index(['tenant_id', 'email'], 'idx_cust_acc_email');
            $table->index(['tenant_id', 'phone'], 'idx_cust_acc_phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_accounts');
    }
};