<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('advance_number', 50);
            $table->string('advance_type', 50)->default('customer'); // customer, operational, employee
            $table->decimal('amount', 20, 4);
            $table->decimal('allocated_amount', 20, 4)->default(0.0000);
            $table->decimal('remaining_amount', 20, 4);
            $table->date('advance_date');
            $table->string('status', 50)->default('active'); // active, fully_allocated, refunded, cancelled
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'advance_number']);
            $table->index(['tenant_id', 'customer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_advances');
    }
};