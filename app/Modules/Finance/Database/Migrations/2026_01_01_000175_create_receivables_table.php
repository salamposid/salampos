<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receivables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('receivable_number', 50);
            $table->string('source_type', 50)->default('sale'); // sale, manual_entry
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->date('issue_date');
            $table->date('due_date');
            $table->decimal('original_amount', 20, 4);
            $table->decimal('paid_amount', 20, 4)->default(0.0000);
            $table->decimal('remaining_amount', 20, 4);
            $table->string('status', 50)->default('unpaid'); // unpaid, partially_paid, paid, written_off
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'receivable_number']);
            $table->index(['tenant_id', 'customer_id', 'status', 'due_date'], 'idx_rec_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receivables');
    }
};