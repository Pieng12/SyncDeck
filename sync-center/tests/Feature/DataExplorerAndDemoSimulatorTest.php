<?php

namespace Tests\Feature;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use Database\Seeders\DemoSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataExplorerAndDemoSimulatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sync.source_driver', 'db');
        config()->set('sync.source_connection', 'sqlite');
        config()->set('sync.target_api.base_url', 'mock');
        config()->set('sync.demo_tables_enabled', true);
        config()->set('sync.demo_write_connection', 'sqlite');
        config()->set('sync_auth.enabled', false);

        $this->seed(DemoSourceSeeder::class);
    }

    public function test_data_explorer_returns_side_by_side_synced_and_pending_rows(): void
    {
        // Sync only categories + products + customers + orders (5 orders)
        $run = SyncRun::query()->create([
            'entity' => 'orders',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);
        app(SyncOrchestrator::class)->run($run);

        // Insert a 6th order directly into source DB (not synced yet)
        DB::table('orders')->insert([
            'id' => 6,
            'customer_id' => 1,
            'order_number' => 'ORD-UNSYNCED-6',
            'status' => 'paid',
            'total_amount' => 99.00,
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->getJson('/api/sync/explorer/orders?limit=25')
            ->assertOk()
            ->assertJsonPath('entity', 'orders')
            ->assertJsonPath('summary.source_shown', 6)
            ->assertJsonPath('summary.target_shown', 5)
            ->assertJsonPath('summary.synced_in_sample', 5)
            ->assertJsonPath('summary.pending_in_sample', 1);

        $firstSourceRow = $response->json('source_rows.0');
        $this->assertSame(6, $firstSourceRow['primary_key']);
        $this->assertSame('ord:6', $firstSourceRow['expected_external_key']);
        $this->assertSame('pending', $firstSourceRow['sync_status']);
    }

    public function test_demo_simulator_is_forbidden_when_disabled(): void
    {
        config()->set('sync.demo_simulator_enabled', false);

        $this->postJson('/api/sync/demo/simulate-order')
            ->assertStatus(403);
    }

    public function test_demo_simulator_inserts_order_and_returns_executed_sql_when_enabled(): void
    {
        config()->set('sync.demo_simulator_enabled', true);

        $beforeOrders = DB::table('orders')->count();
        $beforeItems = DB::table('order_items')->count();

        $response = $this->postJson('/api/sync/demo/simulate-order')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame($beforeOrders + 1, DB::table('orders')->count());
        $this->assertSame($beforeItems + 1, DB::table('order_items')->count());
        $this->assertCount(2, $response->json('executed_sql'));
        $this->assertStringContainsString('INSERT INTO orders', $response->json('executed_sql.0'));
        $this->assertStringContainsString('INSERT INTO order_items', $response->json('executed_sql.1'));
    }

    public function test_reset_target_clears_mock_store_and_watermarks(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'categories',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);
        app(SyncOrchestrator::class)->run($run);

        $this->assertGreaterThan(0, DB::table('sync_mock_ingests')->count());
        $this->assertGreaterThan(0, DB::table('sync_offsets')->count());
        $this->assertGreaterThan(0, DB::table('sync_runs')->count());

        $this->postJson('/api/sync/demo/reset-target')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(0, DB::table('sync_mock_ingests')->count());
        $this->assertSame(0, DB::table('sync_offsets')->count());
        $this->assertSame(0, DB::table('sync_runs')->count());
        // Primary source DB remains intact
        $this->assertSame(3, DB::table('categories')->count());
    }
}
