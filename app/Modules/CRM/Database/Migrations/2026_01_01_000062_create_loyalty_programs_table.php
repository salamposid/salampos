<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('program_name', 150);
            $table->decimal('points_per_amount', 15, 4)->default(10000); // Rp10.000 belanja = 1 poin
            $table->decimal('minimum_transaction', 15, 4)->default(0);
            $table->decimal('redemption_value', 15, 4)->default(100); // 1 poin = Rp100
            $table->integer('expiry_days')->default(365);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'is_active'], 'idx_loyalty_prog_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_programs');
    }
};