<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_record_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')->constrained('sync_runs')->cascadeOnDelete();
            $table->string('entity', 50);
            $table->string('external_key', 150)->nullable();
            $table->string('status', 40);
            $table->text('reason')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['sync_run_id', 'entity', 'status']);
            $table->index(['sync_run_id', 'entity', 'external_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_record_logs');
    }
};
