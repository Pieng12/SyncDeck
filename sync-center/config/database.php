<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

$sourceDriver = (string) env('SOURCE_DB_DRIVER', 'pgsql');

$sourceConnection = match ($sourceDriver) {
    'sqlite' => [
        'driver' => 'sqlite',
        'url' => env('SOURCE_DB_URL'),
        'database' => env('SOURCE_DB_DATABASE', database_path('database.sqlite')),
        'prefix' => '',
        'foreign_key_constraints' => env('SOURCE_DB_FOREIGN_KEYS', true),
    ],
    'pgsql' => [
        'driver' => 'pgsql',
        'url' => env('SOURCE_DB_URL'),
        'host' => env('SOURCE_DB_HOST', '127.0.0.1'),
        'port' => env('SOURCE_DB_PORT', '5432'),
        'database' => env('SOURCE_DB_DATABASE', 'syncdeck_source'),
        'username' => env('SOURCE_DB_USERNAME', ''),
        'password' => env('SOURCE_DB_PASSWORD', ''),
        'charset' => env('SOURCE_DB_CHARSET', 'utf8'),
        'prefix' => '',
        'prefix_indexes' => true,
        'search_path' => env('SOURCE_DB_SCHEMA', 'public'),
        'sslmode' => env('SOURCE_DB_SSLMODE', 'prefer'),
    ],
    'sqlsrv' => [
        'driver' => 'sqlsrv',
        'url' => env('SOURCE_DB_URL'),
        'host' => env('SOURCE_DB_HOST', 'localhost'),
        'port' => env('SOURCE_DB_PORT', '1433'),
        'database' => env('SOURCE_DB_DATABASE', 'syncdeck_source'),
        'username' => env('SOURCE_DB_USERNAME', ''),
        'password' => env('SOURCE_DB_PASSWORD', ''),
        'charset' => env('SOURCE_DB_CHARSET', 'utf8'),
        'prefix' => '',
        'prefix_indexes' => true,
    ],
    default => [
        'driver' => in_array($sourceDriver, ['mysql', 'mariadb'], true) ? $sourceDriver : 'mysql',
        'url' => env('SOURCE_DB_URL'),
        'host' => env('SOURCE_DB_HOST', '127.0.0.1'),
        'port' => env('SOURCE_DB_PORT', '3306'),
        'database' => env('SOURCE_DB_DATABASE', 'syncdeck_source'),
        'username' => env('SOURCE_DB_USERNAME', ''),
        'password' => env('SOURCE_DB_PASSWORD', ''),
        'unix_socket' => env('SOURCE_DB_SOCKET', ''),
        'charset' => env('SOURCE_DB_CHARSET', 'utf8mb4'),
        'collation' => env('SOURCE_DB_COLLATION', 'utf8mb4_unicode_ci'),
        'prefix' => '',
        'prefix_indexes' => true,
        'strict' => true,
        'engine' => null,
        'options' => extension_loaded('pdo_mysql') ? array_filter([
            (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('SOURCE_DB_SSL_CA'),
        ]) : [],
    ],
};

return [

    'default' => env('DB_CONNECTION', 'sqlite'),

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'syncdeck'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'syncdeck'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'syncdeck'),
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'syncdeck'),
            'username' => env('DB_USERNAME', 'sa'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
        ],

        'source_readonly' => $sourceConnection,

        // Optional write connection used exclusively by the Demo Playground when
        // SYNC_DEMO_SIMULATOR_ENABLED=true. The Gateway remains 100% read-only.
        'demo_source_write' => (function () use ($sourceDriver) {
            $writeDriver = (string) env('DEMO_SOURCE_WRITE_DRIVER', $sourceDriver);

            return match ($writeDriver) {
                'sqlite' => [
                    'driver' => 'sqlite',
                    'database' => env('DEMO_SOURCE_WRITE_DATABASE', env('SOURCE_DB_DATABASE', database_path('database.sqlite'))),
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
                'pgsql' => [
                    'driver' => 'pgsql',
                    'host' => env('DEMO_SOURCE_WRITE_HOST', env('SOURCE_DB_HOST', '127.0.0.1')),
                    'port' => env('DEMO_SOURCE_WRITE_PORT', env('SOURCE_DB_PORT', '5432')),
                    'database' => env('DEMO_SOURCE_WRITE_DATABASE', env('SOURCE_DB_DATABASE', 'syncdeck_source')),
                    'username' => env('DEMO_SOURCE_WRITE_USERNAME', 'postgres'),
                    'password' => env('DEMO_SOURCE_WRITE_PASSWORD', ''),
                    'charset' => 'utf8',
                    'prefix' => '',
                    'prefix_indexes' => true,
                    'search_path' => env('SOURCE_DB_SCHEMA', 'public'),
                    'sslmode' => env('SOURCE_DB_SSLMODE', 'prefer'),
                ],
                default => [
                    'driver' => in_array($writeDriver, ['mysql', 'mariadb'], true) ? $writeDriver : 'mysql',
                    'host' => env('DEMO_SOURCE_WRITE_HOST', env('SOURCE_DB_HOST', '127.0.0.1')),
                    'port' => env('DEMO_SOURCE_WRITE_PORT', env('SOURCE_DB_PORT', '3306')),
                    'database' => env('DEMO_SOURCE_WRITE_DATABASE', env('SOURCE_DB_DATABASE', 'syncdeck_source')),
                    'username' => env('DEMO_SOURCE_WRITE_USERNAME', 'root'),
                    'password' => env('DEMO_SOURCE_WRITE_PASSWORD', ''),
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_unicode_ci',
                    'prefix' => '',
                    'prefix_indexes' => true,
                    'strict' => true,
                ],
            };
        })(),

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'syncdeck')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
