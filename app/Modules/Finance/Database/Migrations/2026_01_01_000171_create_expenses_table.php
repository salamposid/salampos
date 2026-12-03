<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->string('expense_number', 50);
            $table->date('expense_date');
            $table->decimal('total_amount', 20, 4)->default(0.0000);
            $table->string('payee_name', 150)->nullable();
            $table->string('status', 50)->default('paid'); // draft, submitted, approved, paid, cancelled
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'expense_number']);
            $table->index(['tenant_id', 'branch_id', 'expense_date', 'status'], 'idx_exp_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};