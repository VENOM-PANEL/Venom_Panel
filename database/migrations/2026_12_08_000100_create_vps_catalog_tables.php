<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vps_plans', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name', 64);
            $table->unsignedInteger('memory_mb');
            $table->unsignedInteger('vcpu');
            $table->unsignedInteger('disk_gb');
            $table->unsignedInteger('price_cents')->nullable();
            $table->string('currency', 8)->default('USD');
            $table->string('description', 191)->nullable();
            $table->boolean('visible')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('vps_os_images', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name', 64);
            $table->string('os_type', 16)->default('linux');
            $table->string('image_key', 64);
            $table->string('image_url', 2048)->nullable();
            $table->unsignedInteger('min_memory_mb')->default(512);
            $table->unsignedInteger('min_disk_gb')->default(10);
            $table->string('icon', 255)->nullable();
            $table->string('description', 191)->nullable();
            $table->boolean('visible')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vps_os_images');
        Schema::dropIfExists('vps_plans');
    }
};
