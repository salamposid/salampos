<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices')->nullOnDelete();
            $table->string('payable_number', 50);
            $table->string('source_type', 50)->default('supplier_invoice'); // supplier_invoice, manual_entry
            $table->unsignedBigInteger('source_id')->nullable();
            $table->date('issue_date');
            $table->date('due_date');
            $table->decimal('original_amount', 20, 4);
            $table->decimal('paid_amount', 20, 4)->default(0.0000);
            $table->decimal('remaining_amount', 20, 4);
            $table->string('status', 50)->default('unpaid'); // unpaid, partially_paid, paid, written_off
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'payable_number']);
            $table->index(['tenant_id', 'supplier_id', 'status', 'due_date'], 'idx_pay_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payables');
    }
};