<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calculation_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->integer('decimal_places_currency')->default(2);
            $table->integer('decimal_places_quantity')->default(4);
            $table->string('tax_calculation_method', 50)->default('row_level'); // row_level, total_level
            $table->string('discount_calculation_method', 50)->default('compound'); // compound, cumulative
            $table->boolean('calculate_tax_after_discount')->default(true);
            $table->boolean('service_charge_taxable')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calculation_settings');
    }
};