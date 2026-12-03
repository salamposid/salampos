<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('financial_transaction_id')->constrained('financial_transactions')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('category_name', 100)->nullable();
            $table->decimal('amount', 20, 4);
            $table->string('description', 255)->nullable();
            $table->timestamps();

            $table->index(['financial_transaction_id'], 'idx_fti_trx_id');
            $table->index(['branch_id'], 'idx_fti_branch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transaction_items');
    }
};