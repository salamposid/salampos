<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_advance_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('financial_advance_id')->constrained('financial_advances')->cascadeOnDelete();
            $table->foreignId('receivable_id')->nullable()->constrained('receivables')->nullOnDelete();
            $table->decimal('allocated_amount', 20, 4);
            $table->date('allocation_date');
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['financial_advance_id'], 'idx_faa_adv_id');
            $table->index(['receivable_id'], 'idx_faa_rec_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_advance_allocations');
    }
};