<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddBackgroundToVpsInstancesTable extends Migration
{
    public function up(): void
    {
        Schema::table('vps_instances', function (Blueprint $table) {
            if (!Schema::hasColumn('vps_instances', 'background')) {
                $table->string('background', 2048)->nullable()->after('image');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vps_instances', function (Blueprint $table) {
            if (Schema::hasColumn('vps_instances', 'background')) {
                $table->dropColumn('background');
            }
        });
    }
}
