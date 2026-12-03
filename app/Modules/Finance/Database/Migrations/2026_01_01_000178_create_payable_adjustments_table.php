<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payable_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('payable_id')->constrained('payables')->cascadeOnDelete();
            $table->string('adjustment_number', 50);
            $table->string('adjustment_type', 50); // credit_note, correction, write_off
            $table->decimal('amount', 20, 4);
            $table->string('reason', 255);
            $table->foreignId('adjusted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'adjustment_number']);
            $table->index(['payable_id'], 'idx_pa_pay_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payable_adjustments');
    }
};