<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calculation_rounding_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('currency_code', 10)->default('IDR');
            $table->string('rounding_method', 50)->default('nearest'); // nearest, floor, ceil
            $table->decimal('rounding_unit', 20, 4)->default(100.0000);
            $table->boolean('apply_to_cash_only')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'branch_id', 'currency_code'], 'idx_crr_t_b_curr');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calculation_rounding_rules');
    }
};