<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('accounting_period_id')->nullable()->constrained('accounting_periods')->nullOnDelete();
            $table->string('entry_number', 50);
            $table->date('entry_date');
            $table->string('entry_type', 50)->default('auto'); // auto, manual, closing, adjusting
            $table->string('source_type', 50)->nullable(); // sale, purchase, expense, payment, payroll
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->text('description')->nullable();
            $table->decimal('total_debit', 20, 4)->default(0.0000);
            $table->decimal('total_credit', 20, 4)->default(0.0000);
            $table->string('status', 50)->default('posted'); // draft, posted, reversed
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'entry_number']);
            $table->index(['tenant_id', 'branch_id', 'entry_date', 'status'], 'idx_je_search');
            $table->index(['source_type', 'source_id'], 'idx_je_source');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
    }
};