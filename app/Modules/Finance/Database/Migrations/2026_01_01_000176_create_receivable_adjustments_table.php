<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receivable_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('receivable_id')->constrained('receivables')->cascadeOnDelete();
            $table->string('adjustment_number', 50);
            $table->string('adjustment_type', 50); // write_off, correction, discount
            $table->decimal('amount', 20, 4);
            $table->string('reason', 255);
            $table->foreignId('adjusted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'adjustment_number']);
            $table->index(['receivable_id'], 'idx_ra_rec_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receivable_adjustments');
    }
};