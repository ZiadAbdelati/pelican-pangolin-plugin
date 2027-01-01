<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('pangolin_subdomains');

        Schema::create('pangolin_routes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->unsignedInteger('allocation_id')->unique();
            $table->foreign('allocation_id')->references('id')->on('allocations')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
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
        Schema::dropIfExists('pangolin_routes');
    }
};
