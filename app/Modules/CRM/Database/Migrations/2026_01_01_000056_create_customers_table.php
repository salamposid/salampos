<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('customer_code', 50);
            $table->enum('customer_type', ['individual', 'business'])->default('individual');
            $table->string('name', 150);
            $table->string('display_name', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->char('phone_last4', 4)->nullable();
            $table->string('email', 100)->nullable();
            $table->string('tax_number', 50)->nullable();
            $table->string('identity_number', 50)->nullable();
            $table->enum('gender', ['male', 'female', 'other'])->nullable();
            $table->date('birth_date')->nullable();
            $table->string('contact_person', 100)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_general_guest')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('merged_to_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->dateTime('merged_at')->nullable();
            $table->foreignId('merged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'customer_code'], 'uq_customer_tenant_code');
            $table->index(['tenant_id', 'phone'], 'idx_cust_phone');
            $table->index(['tenant_id', 'phone_last4'], 'idx_cust_phone_last4');
            $table->index(['tenant_id', 'email'], 'idx_cust_email');
            $table->index(['tenant_id', 'name'], 'idx_cust_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};