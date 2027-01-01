<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sync_comparison_offsets', function (Blueprint $table) {
            $table->id();
            $table->string('entity', 50)->unique();
            $table->timestamp('source_watermark')->nullable();
            $table->timestamp('target_watermark')->nullable();
            $table->timestamp('last_full_scan_at')->nullable();
            $table->unsignedBigInteger('last_run_id')->nullable();
            $table->timestamps();

            $table->index('entity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_comparison_offsets');
    }
};
