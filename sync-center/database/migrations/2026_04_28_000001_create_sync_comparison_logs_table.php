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
        Schema::create('sync_comparison_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sync_run_id');
            $table->string('entity', 50);
            $table->enum('discrepancy_type', ['missing_in_target', 'missing_in_source', 'timestamp_conflict']);
            $table->string('external_key', 255);
            $table->json('source_record')->nullable();
            $table->json('target_record')->nullable();
            $table->json('resolution')->nullable(); // How it was resolved (recreated, deleted, updated, etc)
            $table->enum('status', ['detected', 'resolved', 'ignored'])->default('detected');
            $table->timestamps();

            $table->foreign('sync_run_id')->references('id')->on('sync_runs')->onDelete('cascade');
            $table->index(['sync_run_id', 'entity']);
            $table->index(['entity', 'external_key']);
            $table->index(['discrepancy_type', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_comparison_logs');
    }
};
