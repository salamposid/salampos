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
                if (!Schema::hasColumn('sales_orders', 'idempotency_key')) {
                    $table->string('idempotency_key', 64)->nullable()->after('order_number');
                }
                if (!Schema::hasColumn('sales_orders', 'payload_fingerprint')) {
                    $table->char('payload_fingerprint', 64)->nullable()->after('idempotency_key');
                }
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_so_tenant_idempotency');
            });
        }

        if (!Schema::hasTable('sales_order_sequences')) {
            Schema::create('sales_order_sequences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->date('sequence_date');
                $table->unsignedInteger('last_number')->default(0);
                $table->timestamps();

                $table->unique(['tenant_id', 'sequence_date'], 'uq_so_seq_tenant_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_sequences');

        if (Schema::hasTable('sales_orders')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                $table->dropUnique('uq_so_tenant_idempotency');
                if (Schema::hasColumn('sales_orders', 'payload_fingerprint')) {
                    $table->dropColumn('payload_fingerprint');
                }
                if (Schema::hasColumn('sales_orders', 'idempotency_key')) {
                    $table->dropColumn('idempotency_key');
                }
            });
        }
    }
};
