<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_reconciliation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('financial_reconciliation_id');
            $table->foreignId('financial_transaction_id')->nullable()->constrained('financial_transactions')->nullOnDelete();
            $table->date('transaction_date');
            $table->decimal('amount', 20, 4);
            $table->boolean('is_cleared')->default(true);
            $table->dateTime('cleared_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->foreign('financial_reconciliation_id', 'fk_fri_recon_id')->references('id')->on('financial_reconciliations')->cascadeOnDelete();
            $table->index(['financial_reconciliation_id'], 'idx_fri_recon_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_reconciliation_items');
    }
};