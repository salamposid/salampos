<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->enum('channel', ['whatsapp', 'email', 'sms']);
            $table->enum('consent_status', ['granted', 'revoked'])->default('granted');
            $table->dateTime('consent_date');
            $table->dateTime('revoked_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->unique(['customer_id', 'channel'], 'uq_consent_cust_channel');
            $table->index(['tenant_id', 'consent_status'], 'idx_consent_tenant_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_consents');
    }
};