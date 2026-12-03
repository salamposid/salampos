<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('other_incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('financial_account_id')->constrained('financial_accounts')->restrictOnDelete();
            $table->foreignId('income_category_id')->constrained('income_categories')->restrictOnDelete();
            $table->string('income_number', 50);
            $table->date('income_date');
            $table->decimal('amount', 20, 4);
            $table->string('payer_name', 150)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('received_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'income_number']);
            $table->index(['tenant_id', 'branch_id', 'income_date'], 'idx_oi_search');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('other_incomes');
    }
};