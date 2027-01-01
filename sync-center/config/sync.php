<?php

return [
    // [CUSTOMIZE] Source mode:
    // - 'gateway': pull deltas over HTTP from SyncDeck Gateway (recommended for isolated/offline DBs).
    // - 'db':      query the read-only source DB directly via `source_connection`.
    'source_driver' => env('SYNC_SOURCE_DRIVER', 'gateway'),
    'source_connection' => env('SYNC_SOURCE_CONNECTION', 'source_readonly'),

    // Enables creation of the 5 E-Commerce demo source tables during `php artisan migrate`.
    // Keep `false` when pointing at a real existing database.
    'demo_tables_enabled' => filter_var(env('SYNC_DEMO_TABLES_ENABLED', false), FILTER_VALIDATE_BOOL),

    // Enables the Demo Playground ("Insert Sample Order") and its separate write connection.
    // Always keep `false` in production; the Gateway itself stays 100% read-only.
    'demo_simulator_enabled' => filter_var(env('SYNC_DEMO_SIMULATOR_ENABLED', false), FILTER_VALIDATE_BOOL),
    'demo_write_connection' => env('SYNC_DEMO_WRITE_CONNECTION', 'demo_source_write'),

    // [CUSTOMIZE] Upsert vs Insert-Only behavior:
    // - true  (default): existing target records are updated when re-read or Force-synced.
    // - false (insert-only): records whose external_key already exists in Target are
    //   skipped before sending and logged as `skipped_existing`.
    'upsert_existing_records' => filter_var(env('SYNC_UPSERT_EXISTING_RECORDS', true), FILTER_VALIDATE_BOOL),

    'batch_size' => (int) env('SYNC_BATCH_SIZE', 500),
    'transfer_batch_size' => (int) env('SYNC_TRANSFER_BATCH_SIZE', 100),
    'run_update_every_batches' => (int) env('SYNC_RUN_UPDATE_EVERY_BATCHES', 10),
    'sleep_between_batches_ms' => (int) env('SYNC_SLEEP_BETWEEN_BATCHES_MS', 50),
    'garbage_collect_every_batches' => (int) env('SYNC_GARBAGE_COLLECT_EVERY_BATCHES', 50),
    'track_synced_keys_limit' => (int) env('SYNC_TRACK_SYNCED_KEYS_LIMIT', 5000),
    'record_log_enabled' => filter_var(env('SYNC_RECORD_LOG_ENABLED', true), FILTER_VALIDATE_BOOL),
    'record_log_payload_statuses' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SYNC_RECORD_LOG_PAYLOAD_STATUSES', 'failed,skipped_target,skipped_existing')),
    ))),

    'default_entity' => env('SYNC_AUTO_ENTITY', 'all'),
    'trigger_mode' => env('SYNC_TRIGGER_MODE', 'queue'),
    'use_laravel_queue' => filter_var(env('SYNC_USE_LARAVEL_QUEUE', false), FILTER_VALIDATE_BOOL),

    // Scheduling & Near Real-Time polling options
    'schedule_mode' => env('SYNC_SCHEDULE_MODE', 'scheduled'), // 'scheduled' | 'realtime' | 'manual'
    'schedule_cron' => env('SYNC_SCHEDULE_CRON', '*/15 * * * *'),
    'poll_interval_seconds' => (int) env('SYNC_POLL_INTERVAL_SECONDS', 10),

    'comparison_queue_enabled' => filter_var(env('SYNC_COMPARISON_QUEUE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'comparison_full_scan_hours' => (int) env('SYNC_COMPARISON_FULL_SCAN_HOURS', 24),
    'log_ingest' => filter_var(env('SYNC_LOG_INGEST', false), FILTER_VALIDATE_BOOL),
    'bidirectional_enabled' => filter_var(env('SYNC_BIDIRECTIONAL_ENABLED', false), FILTER_VALIDATE_BOOL),

    'operator_key' => env('SYNC_OPERATOR_KEY'),

    // [CUSTOMIZE] Target REST API destination.
    // - 'mock' (default): writes in-process to `sync_mock_ingests` for demos and tests.
    // - 'https://api.example.com': sends batched JSON payloads with Bearer `TARGET_API_TOKEN`.
    //   See TargetApiWriter.php docblock or README.md for the required 5 REST endpoints.
    'target_api' => [
        // Set to 'mock' (default) to use the built-in Mock Target store for local demos.
        'base_url' => env('TARGET_API_BASE_URL', 'mock'),
        'token' => env('TARGET_API_TOKEN', ''),
        'timeout_seconds' => (int) env('TARGET_API_TIMEOUT_SECONDS', 120),
        'connect_timeout_seconds' => (int) env('TARGET_API_CONNECT_TIMEOUT_SECONDS', 30),
        'retry_attempts' => (int) env('TARGET_API_RETRY_ATTEMPTS', 3),
        'retry_sleep_ms' => (int) env('TARGET_API_RETRY_SLEEP_MS', 1500),
        'ingest_batch_size' => (int) env('TARGET_API_INGEST_BATCH_SIZE', 50),
        'sleep_between_chunks_ms' => (int) env('TARGET_API_SLEEP_BETWEEN_CHUNKS_MS', 50),
    ],

    'gateway' => [
        'base_url' => env('GATEWAY_BASE_URL', 'http://127.0.0.1:8081'),
        'token' => env('GATEWAY_TOKEN', ''),
        'timeout_seconds' => (int) env('GATEWAY_TIMEOUT_SECONDS', 30),
        'signing_key' => env('GATEWAY_SIGNING_KEY', ''),
        'retry_attempts' => (int) env('GATEWAY_RETRY_ATTEMPTS', 3),
        'retry_sleep_ms' => (int) env('GATEWAY_RETRY_SLEEP_MS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Unified Entity Registry  [CUSTOMIZE HERE]
    |--------------------------------------------------------------------------
    |
    | Define every synchronized table ONCE here. To adapt SyncDeck to your own
    | domain, replace the 5 E-Commerce demo entries below with your tables and
    | mirror their table/key definitions in `gateway/config/gateway.php`.
    |
    | SyncDeck automatically derives from this single config:
    | - Forward DAG sync order     (topological sort of `depends_on`)
    | - Reverse rollback order     (children deleted before parents)
    | - Field mapping & casting    (via ConfigRecordMapper)
    | - Parent existence checks    (via `parent_refs` on Mock Target)
    | - Dashboard & Browser UI     (labels, descriptions, tables, counts)
    |
    | Need custom PHP transformation logic? Add to any entity:
    |   'mapper_class' => App\Services\Sync\Mappers\YourCustomMapper::class,
    | implementing RecordMapperInterface.
    |
    */
    'entities' => [
        'categories' => [
            'label' => 'Categories',
            'description' => 'Product catalog categories (root parent).',
            'icon' => 'folder',
            'accent' => 'bg-sky-600',
            'source_table' => env('SYNC_TABLE_CATEGORIES', 'categories'),
            'source_key' => env('SYNC_KEY_CATEGORIES', 'id'),
            'key_type' => env('SYNC_KEY_TYPE_CATEGORIES', 'int'),
            'updated_at_column' => env('SYNC_UPDATED_COL_CATEGORIES', 'updated_at'),
            'target_resource' => 'categories',
            'depends_on' => [],
            'order' => 10,
            'external_key' => [
                'from' => ['id'],
                'prefix' => 'cat',
            ],
            'field_map' => [
                'id' => ['from' => ['id'], 'cast' => 'int'],
                'name' => ['from' => ['name'], 'cast' => 'string'],
                'slug' => ['from' => ['slug'], 'cast' => 'string'],
                'description' => ['from' => ['description'], 'cast' => 'string'],
                'is_active' => ['from' => ['is_active'], 'cast' => 'bool', 'default' => true],
                'updated_at' => ['from' => ['updated_at'], 'cast' => 'datetime'],
            ],
            'parent_refs' => [],
        ],

        'products' => [
            'label' => 'Products',
            'description' => 'Sellable catalog items belonging to a category.',
            'icon' => 'package',
            'accent' => 'bg-indigo-600',
            'source_table' => env('SYNC_TABLE_PRODUCTS', 'products'),
            'source_key' => env('SYNC_KEY_PRODUCTS', 'id'),
            'key_type' => env('SYNC_KEY_TYPE_PRODUCTS', 'int'),
            'updated_at_column' => env('SYNC_UPDATED_COL_PRODUCTS', 'updated_at'),
            'target_resource' => 'products',
            'depends_on' => ['categories'],
            'order' => 20,
            'external_key' => [
                'from' => ['id'],
                'prefix' => 'prod',
            ],
            'field_map' => [
                'id' => ['from' => ['id'], 'cast' => 'int'],
                'category_id' => ['from' => ['category_id'], 'cast' => 'int'],
                'sku' => ['from' => ['sku'], 'cast' => 'string'],
                'name' => ['from' => ['name'], 'cast' => 'string'],
                'price' => ['from' => ['price'], 'cast' => 'float', 'default' => 0.0],
                'stock' => ['from' => ['stock'], 'cast' => 'int', 'default' => 0],
                'is_active' => ['from' => ['is_active'], 'cast' => 'bool', 'default' => true],
                'updated_at' => ['from' => ['updated_at'], 'cast' => 'datetime'],
            ],
            'parent_refs' => [
                'categories' => ['field' => 'category_id', 'prefix' => 'cat'],
            ],
        ],

        'customers' => [
            'label' => 'Customers',
            'description' => 'Customer profiles (root parent for orders).',
            'icon' => 'users',
            'accent' => 'bg-violet-600',
            'source_table' => env('SYNC_TABLE_CUSTOMERS', 'customers'),
            'source_key' => env('SYNC_KEY_CUSTOMERS', 'id'),
            'key_type' => env('SYNC_KEY_TYPE_CUSTOMERS', 'int'),
            'updated_at_column' => env('SYNC_UPDATED_COL_CUSTOMERS', 'updated_at'),
            'target_resource' => 'customers',
            'depends_on' => [],
            'order' => 30,
            'external_key' => [
                'from' => ['id'],
                'prefix' => 'cust',
            ],
            'field_map' => [
                'id' => ['from' => ['id'], 'cast' => 'int'],
                'code' => ['from' => ['code'], 'cast' => 'string'],
                'name' => ['from' => ['name'], 'cast' => 'string'],
                'email' => ['from' => ['email'], 'cast' => 'string'],
                'phone' => ['from' => ['phone'], 'cast' => 'string'],
                'tier' => ['from' => ['tier'], 'cast' => 'string', 'default' => 'standard'],
                'city' => ['from' => ['city'], 'cast' => 'string'],
                'updated_at' => ['from' => ['updated_at'], 'cast' => 'datetime'],
            ],
            'parent_refs' => [],
        ],

        'orders' => [
            'label' => 'Orders',
            'description' => 'Customer order headers linked to customers.',
            'icon' => 'shopping-cart',
            'accent' => 'bg-amber-600',
            'source_table' => env('SYNC_TABLE_ORDERS', 'orders'),
            'source_key' => env('SYNC_KEY_ORDERS', 'id'),
            'key_type' => env('SYNC_KEY_TYPE_ORDERS', 'int'),
            'updated_at_column' => env('SYNC_UPDATED_COL_ORDERS', 'updated_at'),
            'target_resource' => 'orders',
            'depends_on' => ['customers'],
            'order' => 40,
            'external_key' => [
                'from' => ['id'],
                'prefix' => 'ord',
            ],
            'field_map' => [
                'id' => ['from' => ['id'], 'cast' => 'int'],
                'customer_id' => ['from' => ['customer_id'], 'cast' => 'int'],
                'order_number' => ['from' => ['order_number'], 'cast' => 'string'],
                'status' => ['from' => ['status'], 'cast' => 'string', 'default' => 'pending'],
                'total_amount' => ['from' => ['total_amount'], 'cast' => 'float', 'default' => 0.0],
                'ordered_at' => ['from' => ['ordered_at'], 'cast' => 'datetime'],
                'updated_at' => ['from' => ['updated_at'], 'cast' => 'datetime'],
            ],
            'parent_refs' => [
                'customers' => ['field' => 'customer_id', 'prefix' => 'cust'],
            ],
        ],

        'order_items' => [
            'label' => 'Order Items',
            'description' => 'Line items referencing both orders and products (leaf child).',
            'icon' => 'list',
            'accent' => 'bg-emerald-600',
            'source_table' => env('SYNC_TABLE_ORDER_ITEMS', 'order_items'),
            'source_key' => env('SYNC_KEY_ORDER_ITEMS', 'id'),
            'key_type' => env('SYNC_KEY_TYPE_ORDER_ITEMS', 'int'),
            'updated_at_column' => env('SYNC_UPDATED_COL_ORDER_ITEMS', 'updated_at'),
            'target_resource' => 'order_items',
            'depends_on' => ['orders', 'products'],
            'order' => 50,
            'external_key' => [
                'from' => ['id'],
                'prefix' => 'item',
            ],
            'field_map' => [
                'id' => ['from' => ['id'], 'cast' => 'int'],
                'order_id' => ['from' => ['order_id'], 'cast' => 'int'],
                'product_id' => ['from' => ['product_id'], 'cast' => 'int'],
                'quantity' => ['from' => ['quantity'], 'cast' => 'int', 'default' => 1],
                'unit_price' => ['from' => ['unit_price'], 'cast' => 'float', 'default' => 0.0],
                'subtotal' => ['from' => ['subtotal'], 'cast' => 'float', 'default' => 0.0],
                'updated_at' => ['from' => ['updated_at'], 'cast' => 'datetime'],
            ],
            'parent_refs' => [
                'orders' => ['field' => 'order_id', 'prefix' => 'ord'],
                'products' => ['field' => 'product_id', 'prefix' => 'prod'],
            ],
        ],
    ],
];
