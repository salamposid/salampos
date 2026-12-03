<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->boolean('is_tax_enabled')->default(true);
            $table->boolean('is_pkp')->default(false);
            $table->string('npwp', 50)->nullable();
            $table->string('tax_identification_name', 150)->nullable();
            $table->boolean('default_tax_inclusive')->default(false);
            $table->string('tax_calculation_level', 50)->default('item'); // item, subtotal
            $table->string('rounding_mode', 50)->default('half_up');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_settings');
    }
};