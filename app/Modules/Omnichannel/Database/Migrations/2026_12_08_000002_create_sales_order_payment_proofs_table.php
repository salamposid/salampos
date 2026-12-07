<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sales_order_payment_proofs')) {
            Schema::create('sales_order_payment_proofs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
                $table->string('payment_method', 50)->nullable();
                $table->string('sender_name', 120);
                $table->string('sender_bank', 80)->nullable();
                $table->decimal('transfer_amount', 20, 4)->nullable();
                $table->string('file_path', 255);
                $table->string('file_disk', 32)->default('local');
                $table->string('original_filename', 255)->nullable();
                $table->string('mime_type', 100)->nullable();
                $table->unsignedInteger('file_size_bytes')->nullable();
                $table->string('verification_status', 30)->default('pending'); // pending, verified, rejected
                $table->unsignedBigInteger('verified_by_user_id')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->string('rejection_reason', 255)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'sales_order_id', 'created_at'], 'idx_so_proofs_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_payment_proofs');
    }
};
