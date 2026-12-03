<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_merge_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('source_customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('target_customer_id')->constrained('customers')->cascadeOnDelete();
            $table->text('reason');
            $table->json('details')->nullable();
            $table->foreignId('merged_by')->constrained('users')->cascadeOnDelete();
            $table->dateTime('merged_at');
            $table->timestamps();

            $table->index(['tenant_id', 'target_customer_id'], 'idx_cml_target');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_merge_logs');
    }
};