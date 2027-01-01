<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_mock_ingests', function (Blueprint $table) {
            $table->id();
            $table->string('entity', 64);
            $table->string('external_key', 191);
            $table->longText('payload')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['entity', 'external_key']);
            $table->index(['entity', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_mock_ingests');
    }
};
