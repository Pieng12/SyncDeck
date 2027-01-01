<?php

namespace Tests\Feature;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use Database\Seeders\DemoSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseBrowserTest extends TestCase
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

    public function test_database_browser_tables_returns_source_and_target_counts(): void
    {
        $response = $this->getJson('/api/sync/database/tables')
            ->assertOk()
            ->assertJsonPath('target_mode', 'mock');

        $tables = collect($response->json('tables'))->keyBy('key');
        $this->assertSame(3, $tables['categories']['source_count']);
        $this->assertSame(0, $tables['categories']['target_count']);
        $this->assertSame(3, $tables['categories']['pending_count']);
        $this->assertSame(5, $tables['orders']['source_count']);
    }

    public function test_database_browser_rows_returns_source_grid_with_status_and_search_filters(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'orders',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);
        app(SyncOrchestrator::class)->run($run);

        DB::table('orders')->insert([
            'id' => 6,
            'customer_id' => 1,
            'order_number' => 'ORD-PENDING-99',
            'status' => 'paid',
            'total_amount' => 123.45,
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Filter only pending rows
        $pendingRes = $this->getJson('/api/sync/database/rows/orders?db=source&status=pending')
            ->assertOk()
            ->assertJsonPath('counts.total_all', 6)
            ->assertJsonPath('counts.synced', 5)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('pagination.total', 1);

        $this->assertSame('ORD-PENDING-99', $pendingRes->json('rows.0.order_number'));
        $this->assertSame('pending', $pendingRes->json('rows.0._sync_status'));

        // Search filter
        $searchRes = $this->getJson('/api/sync/database/rows/orders?db=source&q=PENDING-99')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $this->assertContains('order_number', $searchRes->json('columns'));
    }

    public function test_database_browser_rows_returns_flattened_target_columns(): void
    {
        $run = SyncRun::query()->create([
            'entity' => 'categories',
            'status' => 'running',
            'force' => false,
            'triggered_by' => 'test',
            'started_at' => now(),
        ]);
        app(SyncOrchestrator::class)->run($run);

        $response = $this->getJson('/api/sync/database/rows/categories?db=target')
            ->assertOk()
            ->assertJsonPath('db', 'target')
            ->assertJsonPath('counts.total_all', 3);

        $columns = $response->json('columns');
        $this->assertContains('external_key', $columns);
        $this->assertContains('name', $columns);
        $this->assertContains('slug', $columns);
        $this->assertContains('received_at', $columns);
        $this->assertSame('cat:3', $response->json('rows.0.external_key'));
    }
}
