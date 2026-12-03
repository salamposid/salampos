<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('transfer_number', 50);
            $table->foreignId('source_account_id')->constrained('financial_accounts')->restrictOnDelete();
            $table->foreignId('destination_account_id')->constrained('financial_accounts')->restrictOnDelete();
            $table->dateTime('transfer_date');
            $table->decimal('amount', 20, 4);
            $table->decimal('admin_fee', 20, 4)->default(0.0000);
            $table->text('notes')->nullable();
            $table->string('status', 50)->default('completed'); // pending, completed, cancelled
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'transfer_number']);
            $table->index(['tenant_id', 'source_account_id', 'destination_account_id'], 'idx_ft_accounts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transfers');
    }
};