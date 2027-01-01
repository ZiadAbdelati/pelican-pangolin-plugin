<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pangolin_subdomains', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('server_id')->unique();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->string('name')->unique();
            $table->unsignedInteger('proxy_port')->nullable();
            $table->unsignedInteger('tcp_resource_id')->nullable();
            $table->unsignedInteger('tcp_target_id')->nullable();
            $table->unsignedInteger('udp_resource_id')->nullable();
            $table->unsignedInteger('udp_target_id')->nullable();
            $table->unsignedInteger('synced_proxy_port')->nullable();
            $table->string('synced_protocols', 32)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pangolin_subdomains');
    }
};
