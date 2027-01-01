<?php

namespace Tests\Feature;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use Database\Seeders\DemoSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SyncOrchestratorTest extends TestCase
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

    public function test_global_sync_processes_all_five_entities_in_dag_order(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'all',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);

        app(SyncOrchestrator::class)->run($run);
        $run = $run->fresh();

        $this->assertSame('succeeded', $run->status);
        $this->assertSame(28, $run->source_count); // 3+6+4+5+10
        $this->assertSame(28, $run->upserted_count);
        $this->assertSame(0, $run->failed_count);

        $this->assertSame(
            ['categories', 'products', 'customers', 'orders', 'order_items'],
            $run->meta['processed_entities'],
        );

        $this->assertSame(3, DB::table('sync_mock_ingests')->where('entity', 'categories')->count());
        $this->assertSame(6, DB::table('sync_mock_ingests')->where('entity', 'products')->count());
        $this->assertSame(4, DB::table('sync_mock_ingests')->where('entity', 'customers')->count());
        $this->assertSame(5, DB::table('sync_mock_ingests')->where('entity', 'orders')->count());
        $this->assertSame(10, DB::table('sync_mock_ingests')->where('entity', 'order_items')->count());
    }

    public function test_incremental_sync_only_transfers_new_records_after_watermark(): void
    {
        $orchestrator = app(SyncOrchestrator::class);

        $first = SyncRun::query()->create([
            'entity' => 'categories',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);
        $orchestrator->run($first);
        $this->assertSame(3, $first->fresh()->upserted_count);

        DB::table('categories')->insert([
            'id' => 4,
            'name' => 'Lighting',
            'slug' => 'lighting',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $second = SyncRun::query()->create([
            'entity' => 'categories',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);
        $orchestrator->run($second);

        $this->assertSame(1, $second->fresh()->source_count);
        $this->assertSame(1, $second->fresh()->upserted_count);
        $this->assertSame(4, DB::table('sync_mock_ingests')->where('entity', 'categories')->count());
    }

    public function test_syncing_child_entity_automatically_syncs_parent_dependencies(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'order_items',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);

        app(SyncOrchestrator::class)->run($run);
        $run = $run->fresh();

        $this->assertSame('succeeded', $run->status);
        $processed = $run->meta['processed_entities'];

        // Verify parents run strictly before children
        $this->assertLessThan(array_search('products', $processed, true), array_search('categories', $processed, true));
        $this->assertLessThan(array_search('orders', $processed, true), array_search('customers', $processed, true));
        $this->assertLessThan(array_search('order_items', $processed, true), array_search('orders', $processed, true));
        $this->assertLessThan(array_search('order_items', $processed, true), array_search('products', $processed, true));
    }

    public function test_mock_target_skips_child_when_parent_is_missing(): void
    {
        $result = app(\App\Services\Sync\MockTargetService::class)->ingest('products', [
            'entity' => 'products',
            'external_key' => 'prod:99',
            'payload' => [
                'id' => 99,
                'name' => 'Orphan Product',
                '_parent_keys' => ['categories' => 'cat:999'],
            ],
        ]);

        $this->assertSame('skipped', $result['processed_status']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertSame(0, DB::table('sync_mock_ingests')->where('entity', 'products')->count());
    }
}
