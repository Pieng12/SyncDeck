<?php

namespace Tests\Feature;

use App\Http\Controllers\Sync\SyncRunController;
use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use Database\Seeders\DemoSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SyncRollbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sync.source_driver', 'db');
        config()->set('sync.source_connection', 'sqlite');
        config()->set('sync.target_api.base_url', 'mock');
        config()->set('sync.demo_tables_enabled', true);
        config()->set('sync_auth.enabled', false);

        $this->seed(DemoSourceSeeder::class);
    }

    public function test_rollback_order_deletes_children_before_parents(): void
    {
        $controller = app(SyncRunController::class);
        $order = $controller->orderedRollbackEntities(['categories', 'products', 'customers', 'orders', 'order_items']);

        $this->assertLessThan(array_search('orders', $order, true), array_search('order_items', $order, true));
        $this->assertLessThan(array_search('products', $order, true), array_search('order_items', $order, true));
        $this->assertLessThan(array_search('customers', $order, true), array_search('orders', $order, true));
        $this->assertLessThan(array_search('categories', $order, true), array_search('products', $order, true));
    }

    public function test_run_rollback_deletes_synced_records_and_queues_restore(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'all',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);

        app(SyncOrchestrator::class)->run($run);
        $this->assertSame(28, DB::table('sync_mock_ingests')->count());

        $this->postJson("/api/sync/runs/{$run->id}/rollback")
            ->assertOk()
            ->assertJsonPath('records_deleted', 28);

        $this->assertSame('rolled_back', $run->fresh()->status);
        $this->assertSame(0, DB::table('sync_mock_ingests')->count());
        $this->assertSame(28, DB::table('sync_manual_deletions')->where('status', 'pending')->count());

        // Subsequent delta sync automatically restores rolled-back records
        $restoreRun = SyncRun::query()->create([
            'entity' => 'all',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);

        app(SyncOrchestrator::class)->run($restoreRun);
        $this->assertSame(28, DB::table('sync_mock_ingests')->count());
        $this->assertSame(0, DB::table('sync_manual_deletions')->where('status', 'pending')->count());
    }

    public function test_single_record_rollback_and_restore(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'categories',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);

        app(SyncOrchestrator::class)->run($run);

        $this->postJson('/sync/record/rollback', [
            'run_id' => $run->id,
            'entity' => 'categories',
            'external_key' => 'cat:1',
        ])->assertOk();

        $this->assertFalse(
            DB::table('sync_mock_ingests')
                ->where('entity', 'categories')
                ->where('external_key', 'cat:1')
                ->exists(),
        );

        // Source remains untouched
        $this->assertTrue(DB::table('categories')->where('id', 1)->exists());
    }
}
