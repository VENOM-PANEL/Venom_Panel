<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vps_instances', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('user_id')->index();
            $table->string('name', 64);
            $table->string('hostname', 64);
            $table->string('os', 16)->default('linux');
            $table->string('image', 64)->default('debian-12');
            $table->unsignedInteger('memory_mb')->default(1024);
            $table->unsignedInteger('vcpu')->default(1);
            $table->unsignedInteger('disk_gb')->default(20);
            $table->string('operation', 64)->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vps_instances');
    }
};
