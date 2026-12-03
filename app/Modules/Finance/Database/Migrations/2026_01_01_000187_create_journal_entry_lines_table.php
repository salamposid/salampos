<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete(); // Branch Tagging
            $table->decimal('debit', 20, 4)->default(0.0000);
            $table->decimal('credit', 20, 4)->default(0.0000);
            $table->string('description', 255)->nullable();
            $table->timestamps();

            $table->index(['journal_entry_id'], 'idx_jel_entry_id');
            $table->index(['tenant_id', 'account_id', 'branch_id'], 'idx_jel_acc_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entry_lines');
    }
};