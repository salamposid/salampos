<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('expense_id')->constrained('expenses')->cascadeOnDelete();
            $table->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('amount', 20, 4);
            $table->decimal('tax_amount', 20, 4)->default(0.0000);
            $table->timestamps();

            $table->index(['expense_id'], 'idx_ei_expense_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_items');
    }
};