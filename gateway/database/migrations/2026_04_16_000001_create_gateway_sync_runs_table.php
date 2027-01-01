<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('gateway_sync_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('run_id', 64)->index();
            $table->string('entity', 64)->index();
            $table->string('request_ip', 64)->nullable();
            $table->string('last_key_before', 255)->nullable();
            $table->string('last_key_after', 255)->nullable();
            $table->unsignedInteger('record_count')->default(0);
            $table->unsignedInteger('limit_count')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->string('status', 32)->default('started')->index();
            $table->text('error_message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_sync_runs');
    }
};
