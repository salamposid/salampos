<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales_orders')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                if (!Schema::hasColumn('sales_orders', 'delivery_method')) {
                    $table->string('delivery_method', 30)->nullable()->after('shipping_postal_code');
                }
                if (!Schema::hasColumn('sales_orders', 'shipping_provider_id')) {
                    $table->unsignedBigInteger('shipping_provider_id')->nullable()->after('delivery_method');
                }
                if (!Schema::hasColumn('sales_orders', 'shipping_rate_id')) {
                    $table->unsignedBigInteger('shipping_rate_id')->nullable()->after('shipping_provider_id');
                }
                if (!Schema::hasColumn('sales_orders', 'shipping_service_name')) {
                    $table->string('shipping_service_name', 150)->nullable()->after('shipping_rate_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales_orders')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                foreach (['shipping_service_name', 'shipping_rate_id', 'shipping_provider_id', 'delivery_method'] as $col) {
                    if (Schema::hasColumn('sales_orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
