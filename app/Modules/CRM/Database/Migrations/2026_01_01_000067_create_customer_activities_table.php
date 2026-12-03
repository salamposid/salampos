<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('activity_type', ['call', 'visit', 'meeting', 'complaint', 'follow_up', 'notes'])->default('notes');
            $table->string('subject', 200);
            $table->text('description')->nullable();
            $table->dateTime('activity_date');
            $table->timestamps();

            $table->index(['tenant_id', 'customer_id', 'activity_date'], 'idx_ca_cust_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_activities');
    }
};