<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_approval_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('approver_role_id')->constrained('roles')->restrictOnDelete();
            $table->string('threshold_type', 50)->default('percentage'); // percentage, amount
            $table->decimal('threshold_value', 20, 4)->default(0.0000);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'branch_id', 'approver_role_id'], 'idx_dar_t_b_role');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_approval_rules');
    }
};