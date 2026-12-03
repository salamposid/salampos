<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('business_name', 150)->nullable()->after('display_name');
            $table->string('id_card_photo_path', 255)->nullable()->after('notes');
            $table->string('selfie_photo_path', 255)->nullable()->after('id_card_photo_path');
            $table->string('store_photo_path', 255)->nullable()->after('selfie_photo_path');
            $table->enum('verification_status', ['approved', 'pending', 'rejected'])
                ->default('approved')
                ->after('is_active');
            $table->foreignId('verified_by')->nullable()->after('verification_status')
                ->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable()->after('verified_by');
            $table->text('rejection_reason')->nullable()->after('verified_at');

            $table->index(['tenant_id', 'verification_status'], 'idx_cust_verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex('idx_cust_verification_status');
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn([
                'business_name',
                'id_card_photo_path',
                'selfie_photo_path',
                'store_photo_path',
                'verification_status',
                'verified_at',
                'rejection_reason',
            ]);
        });
    }
};
