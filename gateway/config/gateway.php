<?php

return [
    'source_connection' => env('GATEWAY_SOURCE_CONNECTION', 'source_readonly'),
    'auth_token' => env('GATEWAY_TOKEN'),
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('GATEWAY_ALLOWED_IPS', '127.0.0.1,::1'))))),
    'max_limit' => (int) env('GATEWAY_MAX_LIMIT', 500),
    'rate_limit_per_minute' => (int) env('GATEWAY_RATE_LIMIT_PER_MINUTE', 120),

    'replay_protection' => [
        'enabled' => filter_var(env('GATEWAY_REPLAY_ENABLED', false), FILTER_VALIDATE_BOOL),
        'max_skew_seconds' => (int) env('GATEWAY_MAX_SKEW_SECONDS', 300),
        'nonce_ttl_seconds' => (int) env('GATEWAY_NONCE_TTL_SECONDS', 300),
        'signing_key' => env('GATEWAY_SIGNING_KEY', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Exportable Source Entities  [CUSTOMIZE HERE]
    |--------------------------------------------------------------------------
    |
    | To adapt SyncDeck Gateway to your own database, replace the demo
    | E-Commerce entries below with your read-only source tables. Keep the
    | entity keys (e.g. 'orders') identical to sync-center/config/sync.php.
    |
    | Supported keys per entity:
    | - table:             source database table name
    | - key:               primary / watermark column for keyset pagination
    | - key_type:          'int' or 'string' (prevents PgSQL/SQLite type bugs)
    | - updated_at_column: column checked when `since_ts` is passed for updates
    | - fields:            ['*'] to export all columns, or an explicit allowlist
    | - where:             optional filter tuples, e.g. [['is_active', '=', true]]
    |
    */
    'entities' => [
        'categories' => [
            'table' => env('GATEWAY_TABLE_CATEGORIES', 'categories'),
            'key' => env('GATEWAY_KEY_CATEGORIES', 'id'),
            'key_type' => env('GATEWAY_KEY_TYPE_CATEGORIES', 'int'),
            'updated_at_column' => env('GATEWAY_UPDATED_COL_CATEGORIES', 'updated_at'),
            'fields' => ['*'],
            'where' => [],
        ],
        'products' => [
            'table' => env('GATEWAY_TABLE_PRODUCTS', 'products'),
            'key' => env('GATEWAY_KEY_PRODUCTS', 'id'),
            'key_type' => env('GATEWAY_KEY_TYPE_PRODUCTS', 'int'),
            'updated_at_column' => env('GATEWAY_UPDATED_COL_PRODUCTS', 'updated_at'),
            'fields' => ['*'],
            'where' => [],
        ],
        'customers' => [
            'table' => env('GATEWAY_TABLE_CUSTOMERS', 'customers'),
            'key' => env('GATEWAY_KEY_CUSTOMERS', 'id'),
            'key_type' => env('GATEWAY_KEY_TYPE_CUSTOMERS', 'int'),
            'updated_at_column' => env('GATEWAY_UPDATED_COL_CUSTOMERS', 'updated_at'),
            'fields' => ['*'],
            'where' => [],
        ],
        'orders' => [
            'table' => env('GATEWAY_TABLE_ORDERS', 'orders'),
            'key' => env('GATEWAY_KEY_ORDERS', 'id'),
            'key_type' => env('GATEWAY_KEY_TYPE_ORDERS', 'int'),
            'updated_at_column' => env('GATEWAY_UPDATED_COL_ORDERS', 'updated_at'),
            'fields' => ['*'],
            'where' => [],
        ],
        'order_items' => [
            'table' => env('GATEWAY_TABLE_ORDER_ITEMS', 'order_items'),
            'key' => env('GATEWAY_KEY_ORDER_ITEMS', 'id'),
            'key_type' => env('GATEWAY_KEY_TYPE_ORDER_ITEMS', 'int'),
            'updated_at_column' => env('GATEWAY_UPDATED_COL_ORDER_ITEMS', 'updated_at'),
            'fields' => ['*'],
            'where' => [],
        ],
    ],
];
