<?php

namespace Tests\Unit;

use App\Services\Sync\Mappers\ConfigRecordMapper;
use Tests\TestCase;

class ConfigRecordMapperTest extends TestCase
{
    public function test_maps_product_fields_with_casting_and_parent_refs(): void
    {
        $mapper = new ConfigRecordMapper();

        $mapped = $mapper->map('products', [
            'id' => '7',
            'category_id' => '2',
            'sku' => ' OFC-009 ',
            'name' => ' Desk Lamp ',
            'price' => '49.995',
            'stock' => '15',
            'is_active' => '1',
            'updated_at' => '2026-05-01 10:20:30',
            '_sync_key' => '7',
        ]);

        $this->assertSame('products', $mapped['entity']);
        $this->assertSame('prod:7', $mapped['external_key']);
        $this->assertSame(7, $mapped['payload']['id']);
        $this->assertSame(2, $mapped['payload']['category_id']);
        $this->assertSame('OFC-009', $mapped['payload']['sku']);
        $this->assertSame('Desk Lamp', $mapped['payload']['name']);
        $this->assertSame(50.0, $mapped['payload']['price']);
        $this->assertSame(15, $mapped['payload']['stock']);
        $this->assertTrue($mapped['payload']['is_active']);
        $this->assertSame(['categories' => 'cat:2'], $mapped['payload']['_parent_keys']);
    }

    public function test_normalizes_zero_dates_to_null_and_supports_passthrough(): void
    {
        config()->set('sync.entities.custom_events', [
            'source_key' => 'event_id',
            'passthrough' => true,
            'external_key' => ['from' => ['event_id'], 'prefix' => 'evt'],
        ]);

        $mapper = new ConfigRecordMapper();

        $order = $mapper->map('orders', [
            'id' => 1,
            'customer_id' => 1,
            'order_number' => 'ORD-1',
            'ordered_at' => '0000-00-00 00:00:00',
            'updated_at' => '0000-00-00',
        ]);

        $this->assertArrayNotHasKey('ordered_at', $order['payload']);
        $this->assertArrayNotHasKey('updated_at', $order['payload']);

        $event = $mapper->map('custom_events', [
            'event_id' => 'abc-9',
            'kind' => 'clicked',
            '_sync_key' => 'abc-9',
            '_sync_source_table' => 'events',
        ]);

        $this->assertSame('evt:abc-9', $event['external_key']);
        $this->assertSame('clicked', $event['payload']['kind']);
        $this->assertArrayNotHasKey('_sync_source_table', $event['payload']);
    }
}
