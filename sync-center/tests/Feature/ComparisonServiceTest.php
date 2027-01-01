<?php

namespace Tests\Feature;

use App\Services\Sync\Comparisons\ComparisonService;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use App\Models\Sync\SyncRun;
use Database\Seeders\DemoSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ComparisonServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sync.source_driver', 'db');
        config()->set('sync.source_connection', 'sqlite');
        config()->set('sync.target_api.base_url', 'mock');
        config()->set('sync.demo_tables_enabled', true);

        $this->seed(DemoSourceSeeder::class);
    }

    public function test_detects_missing_in_target_and_missing_in_source(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'categories',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);

        app(SyncOrchestrator::class)->run($run);

        // Remove cat:2 from target (missing_in_target)
        DB::table('sync_mock_ingests')
            ->where('entity', 'categories')
            ->where('external_key', 'cat:2')
            ->delete();

        // Add orphaned cat:999 in target (missing_in_source)
        DB::table('sync_mock_ingests')->insert([
            'entity' => 'categories',
            'external_key' => 'cat:999',
            'payload' => json_encode(['external_key' => 'cat:999']),
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $discrepancies = app(ComparisonService::class)->compare('categories', $run, forceFullScan: true);

        $missingTarget = collect($discrepancies['missing_in_target'])->pluck('external_key')->all();
        $missingSource = collect($discrepancies['missing_in_source'])->pluck('external_key')->all();

        $this->assertSame(['cat:2'], $missingTarget);
        $this->assertSame(['cat:999'], $missingSource);
    }
}
