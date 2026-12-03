<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('financial_account_id')->constrained('financial_accounts')->restrictOnDelete();
            $table->string('transaction_number', 50);
            $table->dateTime('transaction_date');
            $table->string('direction', 20); // in, out
            $table->decimal('amount', 20, 4);
            $table->decimal('balance_after', 20, 4)->default(0.0000);
            $table->string('source_type', 50); // payment, expense, other_income, transfer, advance
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->char('idempotency_key', 36)->nullable();
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'transaction_number']);
            $table->unique(['tenant_id', 'financial_account_id', 'payment_id', 'direction'], 'uq_fin_trx_payment');
            $table->index(['tenant_id', 'financial_account_id', 'transaction_date'], 'idx_ftx_acc_date');
            $table->index(['idempotency_key'], 'idx_ftx_idem');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transactions');
    }
};