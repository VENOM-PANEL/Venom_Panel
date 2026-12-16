<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vps_plans', function (Blueprint $table) {
            $table->unsignedInteger('node_id')->nullable()->after('key')->index();
            $table->foreign('node_id')->references('id')->on('nodes')->nullOnDelete();
        });

        Schema::table('vps_instances', function (Blueprint $table) {
            $table->string('ssh_username', 32)->default('venom')->after('hostname');
        });
    }

    public function down(): void
    {
        Schema::table('vps_instances', function (Blueprint $table) {
            $table->dropColumn('ssh_username');
        });

        Schema::table('vps_plans', function (Blueprint $table) {
            $table->dropForeign(['node_id']);
            $table->dropColumn('node_id');
        });
    }
};
