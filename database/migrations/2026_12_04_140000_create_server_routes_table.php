<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_routes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('server_id');
            $table->string('provider', 32)->default('bore');
            $table->string('target_host', 191)->nullable();
            $table->unsignedInteger('target_port')->nullable();
            $table->string('status', 32)->default('stopped');
            $table->string('address', 191)->nullable();
            $table->longText('logs')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'provider']);
            $table->foreign('server_id')->references('id')->on('servers')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_routes');
    }
};
