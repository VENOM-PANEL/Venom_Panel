<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->unsignedSmallInteger('vps_api_port')->default(8787)->after('daemonListen');
            $table->string('vps_api_scheme', 8)->default('http')->after('vps_api_port');
        });

        Schema::table('vps_instances', function (Blueprint $table) {
            $table->unsignedInteger('node_id')->nullable()->after('user_id')->index();
            $table->foreign('node_id')->references('id')->on('nodes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vps_instances', function (Blueprint $table) {
            $table->dropForeign(['node_id']);
            $table->dropColumn('node_id');
        });

        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn(['vps_api_port', 'vps_api_scheme']);
        });
    }
};
