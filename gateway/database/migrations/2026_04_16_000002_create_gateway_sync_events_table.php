<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('gateway_sync_events', function (Blueprint $table): void {
            $table->id();
            $table->string('run_id', 64)->index();
            $table->string('entity', 64)->index();
            $table->string('event_type', 64)->index();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_sync_events');
    }
};
