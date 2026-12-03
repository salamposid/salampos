<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('slug', 100);
            $table->string('domain', 150)->nullable();
            $table->string('tagline', 255)->nullable();
            $table->text('description')->nullable();
            $table->string('logo_url', 255)->nullable();
            $table->string('banner_url', 255)->nullable();
            $table->string('primary_color', 20)->default('#000000');
            $table->boolean('is_published')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['slug']);
            $table->unique(['domain']);
            $table->index(['tenant_id', 'is_published']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_stores');
    }
};