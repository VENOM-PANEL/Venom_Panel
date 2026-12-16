<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('allow_vps')->default(true)->after('root_admin');
            $table->unsignedInteger('vps_max_instances')->nullable()->after('allow_vps');
            $table->unsignedInteger('vps_max_memory_mb')->nullable()->after('vps_max_instances');
            $table->unsignedInteger('vps_max_disk_gb')->nullable()->after('vps_max_memory_mb');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['allow_vps', 'vps_max_instances', 'vps_max_memory_mb', 'vps_max_disk_gb']);
        });
    }
};
