<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncAuthAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sync_auth.enabled', true);
        config()->set('sync_auth.username', 'admin');
        config()->set('sync_auth.email', 'admin@syncdeck.local');
        config()->set('sync_auth.password', 'syncdeck-demo');
        config()->set('sync.target_api.base_url', 'mock');
    }

    public function test_unauthenticated_visitor_is_redirected_to_signin(): void
    {
        $this->get('/sync')->assertRedirect('/signin');
    }

    public function test_operator_can_sign_in_and_fetch_dynamic_meta_summary(): void
    {
        $this->post('/signin', [
            'identifier' => 'admin',
            'password' => 'syncdeck-demo',
        ])->assertRedirect('/sync');

        $response = $this->getJson('/sync/meta-summary')->assertOk();

        $response->assertJsonPath('target_mode', 'mock');
        $keys = collect($response->json('entities_schema'))->pluck('key')->all();
        $this->assertSame(['categories', 'products', 'customers', 'orders', 'order_items'], $keys);
    }
}
