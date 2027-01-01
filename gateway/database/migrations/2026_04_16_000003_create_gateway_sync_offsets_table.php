<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('gateway_sync_offsets', function (Blueprint $table): void {
            $table->id();
            $table->string('entity', 64)->unique();
            $table->string('last_key', 255)->nullable();
            $table->string('last_run_id', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_sync_offsets');
    }
};
