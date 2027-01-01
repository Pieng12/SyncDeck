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
        Schema::table('sync_comparison_offsets', function (Blueprint $table) {
            $table->string('source_checksum', 64)->nullable()->after('target_watermark');
            $table->string('target_checksum', 64)->nullable()->after('source_checksum');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sync_comparison_offsets', function (Blueprint $table) {
            $table->dropColumn(['source_checksum', 'target_checksum']);
        });
    }
};
