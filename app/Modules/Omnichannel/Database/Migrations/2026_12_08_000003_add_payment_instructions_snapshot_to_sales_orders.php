<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('sales_orders', 'payment_instructions_snapshot')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                $table->json('payment_instructions_snapshot')->nullable()->after('payment_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales_orders', 'payment_instructions_snapshot')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                $table->dropColumn('payment_instructions_snapshot');
            });
        }
    }
};
