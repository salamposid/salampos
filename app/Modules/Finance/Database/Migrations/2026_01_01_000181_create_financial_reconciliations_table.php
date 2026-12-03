<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('financial_account_id')->constrained('financial_accounts')->restrictOnDelete();
            $table->string('reconciliation_number', 50);
            $table->date('statement_date');
            $table->decimal('statement_balance', 20, 4);
            $table->decimal('book_balance', 20, 4);
            $table->decimal('difference', 20, 4)->default(0.0000);
            $table->string('status', 50)->default('draft'); // draft, reconciled, cancelled
            $table->text('notes')->nullable();
            $table->foreignId('reconciled_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'reconciliation_number']);
            $table->index(['tenant_id', 'financial_account_id', 'status'], 'idx_fr_t_acc_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_reconciliations');
    }
};