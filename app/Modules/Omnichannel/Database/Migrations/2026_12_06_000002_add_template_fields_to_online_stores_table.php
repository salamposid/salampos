<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_stores', function (Blueprint $table) {
            if (!Schema::hasColumn('online_stores', 'template_key')) {
                $table->string('template_key', 64)->default('default')->after('primary_color');
                $table->index('template_key', 'online_stores_template_key_index');
            }
            if (!Schema::hasColumn('online_stores', 'template_version')) {
                $table->string('template_version', 24)->default('1.0.0')->after('template_key');
            }
            if (!Schema::hasColumn('online_stores', 'template_customization')) {
                $table->json('template_customization')->nullable()->after('template_version');
            }
        });
    }

    public function down(): void
    {
        Schema::table('online_stores', function (Blueprint $table) {
            if (Schema::hasColumn('online_stores', 'template_customization')) {
                $table->dropColumn('template_customization');
            }
            if (Schema::hasColumn('online_stores', 'template_version')) {
                $table->dropColumn('template_version');
            }
            if (Schema::hasColumn('online_stores', 'template_key')) {
                $table->dropIndex('online_stores_template_key_index');
                $table->dropColumn('template_key');
            }
        });
    }
};
