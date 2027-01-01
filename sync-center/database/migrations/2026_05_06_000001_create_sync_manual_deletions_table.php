<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_manual_deletions', function (Blueprint $table): void {
            $table->id();
            $table->string('entity', 64);
            $table->string('external_key', 191);
            $table->string('status', 24)->default('pending'); // pending|restored
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->string('deleted_by', 100)->nullable();
            $table->unsignedBigInteger('sync_run_id')->nullable();
            $table->timestamps();

            $table->unique(['entity', 'external_key']);
            $table->index(['status', 'entity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_manual_deletions');
    }
};

