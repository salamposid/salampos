<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_rfm_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->integer('recency_days')->default(0);
            $table->integer('frequency_count')->default(0);
            $table->decimal('monetary_value', 20, 4)->default(0);
            $table->unsignedTinyInteger('recency_score')->default(1);
            $table->unsignedTinyInteger('frequency_score')->default(1);
            $table->unsignedTinyInteger('monetary_score')->default(1);
            $table->string('rfm_score', 10)->default('111');
            $table->enum('segment_label', [
                'champions',
                'loyal',
                'potential',
                'new_customers',
                'need_attention',
                'at_risk',
                'hibernating'
            ])->default('new_customers');
            $table->dateTime('calculated_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'customer_id'], 'uq_rfm_cust');
            $table->index(['tenant_id', 'segment_label'], 'idx_rfm_segment');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_rfm_segments');
    }
};