<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GatewaySyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('gateway.auth_token', 'secret-token');
        config()->set('gateway.allowed_ips', ['127.0.0.1']);
        config()->set('gateway.replay_protection.enabled', false);
        config()->set('gateway.source_connection', 'sqlite');

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function test_health_endpoint_returns_ok(): void
    {
        $this->getJson('/api/gateway/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('service', 'syncdeck-gateway')
            ->assertJsonPath('source.driver', 'sqlite')
            ->assertJsonPath('source.read_only', true);
    }

    public function test_protected_endpoints_require_bearer_token(): void
    {
        $this->getJson('/api/gateway/summary')->assertStatus(401);
        $this->getJson('/api/gateway/states')->assertStatus(401);
        $this->getJson('/api/gateway/export/categories')->assertStatus(401);
    }

    public function test_ip_allowlist_blocks_unauthorized_ip(): void
    {
        config()->set('gateway.allowed_ips', ['10.0.0.5']);

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/gateway/states')
            ->assertStatus(403)
            ->assertJsonPath('message', 'Forbidden for this IP address.');
    }

    public function test_delta_export_handles_integer_watermarks_without_lexicographical_bug(): void
    {
        $now = now();
        for ($i = 1; $i <= 12; $i++) {
            DB::table('categories')->insert([
                'id' => $i,
                'name' => "Category {$i}",
                'slug' => "category-{$i}",
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // With string comparison in SQLite, '10' < '9' would return 0 rows!
        // With typed int watermark, IDs 10, 11, 12 must all be returned.
        $response = $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/gateway/export/categories?since_key=9&limit=50')
            ->assertOk()
            ->assertJsonPath('record_count', 3)
            ->assertJsonPath('last_key_after', '12');

        $ids = collect($response->json('records'))->pluck('id')->all();
        $this->assertSame([10, 11, 12], $ids);
    }

    public function test_delta_export_includes_updated_records_via_since_ts(): void
    {
        $old = now()->subHours(2)->format('Y-m-d H:i:s');
        $sinceTs = now()->subHour()->format('Y-m-d H:i:s');
        $recent = now()->format('Y-m-d H:i:s');

        DB::table('categories')->insert([
            ['id' => 1, 'name' => 'Old', 'slug' => 'old', 'is_active' => true, 'created_at' => $old, 'updated_at' => $old],
            ['id' => 2, 'name' => 'Updated', 'slug' => 'updated', 'is_active' => true, 'created_at' => $old, 'updated_at' => $recent],
        ]);

        $response = $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/gateway/export/categories?since_key=2&since_ts='.urlencode($sinceTs))
            ->assertOk()
            ->assertJsonPath('record_count', 1);

        $this->assertSame(2, $response->json('records.0.id'));
    }

    public function test_states_endpoint_returns_total_and_pending_counts(): void
    {
        $now = now();
        for ($i = 1; $i <= 5; $i++) {
            DB::table('categories')->insert([
                'id' => $i,
                'name' => "Cat {$i}",
                'slug' => "cat-{$i}",
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Export first 2 records to advance offset to 2
        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/gateway/export/categories?limit=2')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/gateway/state/categories')
            ->assertOk()
            ->assertJsonPath('total_rows', 5)
            ->assertJsonPath('pending_rows', 3)
            ->assertJsonPath('last_key', '2');
    }

    public function test_replay_protection_validates_hmac_and_blocks_reused_nonce(): void
    {
        config()->set('gateway.replay_protection.enabled', true);
        config()->set('gateway.replay_protection.signing_key', 'hmac-test-key');

        $ts = (string) now()->timestamp;
        $nonce = 'nonce-unique-123';
        $signature = hash_hmac('sha256', $ts.'|'.$nonce, 'hmac-test-key');

        // Missing headers rejected
        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/gateway/states')
            ->assertStatus(401);

        // First signed request passes
        $this->withHeaders([
            'Authorization' => 'Bearer secret-token',
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Nonce' => $nonce,
            'X-Sync-Signature' => $signature,
        ])->getJson('/api/gateway/states')->assertOk();

        // Replayed nonce rejected with 409
        $this->withHeaders([
            'Authorization' => 'Bearer secret-token',
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Nonce' => $nonce,
            'X-Sync-Signature' => $signature,
        ])->getJson('/api/gateway/states')->assertStatus(409);

        // Bad signature rejected with 401
        $this->withHeaders([
            'Authorization' => 'Bearer secret-token',
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Nonce' => 'nonce-other-456',
            'X-Sync-Signature' => 'invalid-signature',
        ])->getJson('/api/gateway/states')->assertStatus(401);
    }
}
