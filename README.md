# SyncDeck

**A lightweight, config-driven incremental database-to-API sync engine & control center.**

SyncDeck is a pragmatic alternative to **Kafka + Debezium** for teams that need to pull data incrementally from read-only legacy or offline databases (PostgreSQL, MySQL/MariaDB, SQLite, SQL Server) and push it reliably to cloud REST APIs-complete with DAG dependency ordering, pause/resume, run- and record-level rollback, reconciliation reports, and a React control dashboard.

![SyncDeck Demo](docs/demo.gif)

---

## Architecture

```mermaid
flowchart LR
    subgraph Source["Read-Only Source DB"]
        DB["PostgreSQL / MySQL / SQLite / SQL Server\ncategories -> products\ncustomers -> orders -> order_items"]
    end

    subgraph GW["gateway/ (:8081)"]
        API["Delta Export API\n/api/gateway/health\n/api/gateway/states\n/api/gateway/export/{entity}"]
        SEC["Bearer Token + IP Allowlist\n+ Optional HMAC Replay Protection"]
    end

    subgraph SC["sync-center/ (:8090)"]
        UI["Inertia React Dashboard\nStart / Pause / Resume\nRollback / Comparison Report"]
        ORCH["SyncOrchestrator\nDAG Ordering & ConfigRecordMapper"]
        SCHED["Scheduled Cron / Near Real-Time Poller"]
        MOCK["Built-in Mock Target Store"]
    end

    DB -->|Read-Only Query Builder| API
    SEC --> API
    ORCH -->|HTTP or Direct DB| SEC
    UI --> ORCH
    SCHED --> ORCH
    ORCH -->|Demo Mode| MOCK
    ORCH -->|Production| CLOUD["External REST Target API"]
```

---

## Features

- **Monorepo Layout:**
  - `gateway/` - Lightweight read-only delta export gateway API with Bearer token auth, IP allowlisting, rate limiting, and optional HMAC-SHA256 replay protection.
  - `sync-center/` - Laravel 13 + Inertia React control center with DAG orchestration, state tracking, comparison reports, and a built-in Mock Target API.
- **Multi-DB Read-Only Support:** Driver-aware `source_readonly` connection supporting **PostgreSQL**, **MySQL/MariaDB**, **SQLite**, and **SQL Server** via Laravel Query Builder with type-safe numeric/string watermark comparisons.
- **100% Config-Driven Entity Registry:** Define each entity once in `sync-center/config/sync.php` to automatically drive:
  - Forward **DAG sync order** (topological sort of `depends_on`)
  - Reverse **rollback deletion order** (leaves deleted before parents)
  - Field mapping, fallback columns, type casting, and key prefixing via `ConfigRecordMapper`
  - Dashboard cards, labels, icons, and dependency flow
- **Safe Rollback & Restore:** Delete an entire run or a single record from the target store while keeping the source database untouched. Deleted records are queued for automatic restore on the next sync.
- **Flexible Sync Modes:** Manual triggers, cron-based scheduling (`SYNC_SCHEDULE_MODE=scheduled`), or near real-time delta polling (`php artisan sync:poll`).
- **Demo Domain Included:** Universal 3-level E-Commerce DAG (`categories` → `products`, `customers` → `orders` → `order_items`).

---

## 1-Click Docker Demo

Start PostgreSQL 16 (pre-seeded with sample E-Commerce data), SyncDeck Gateway (`:8081`), SyncDeck Control Center (`:8090`), and the queue worker with a single command:

```bash
docker compose up --build
```

Then open **http://localhost:8090** and sign in with the demo operator credentials:

- **Username:** `admin`
- **Password:** `syncdeck-demo`

> Want to test with MySQL 8.4 instead? Start the optional MySQL profile with:
> `docker compose --profile mysql up --build`

---

## Local Development (Without Docker, SQLite Demo)

```bash
# 1. Start the Control Center in direct SQLite demo mode
cd sync-center
cp .env.example .env
# In .env set:
#   SYNC_SOURCE_DRIVER=db
#   SOURCE_DB_DRIVER=sqlite
#   SOURCE_DB_DATABASE=database/database.sqlite
#   SYNC_DEMO_TABLES_ENABLED=true
#   TARGET_API_BASE_URL=mock

composer install
php artisan key:generate
php artisan migrate --seed
npm install
npm run build
php artisan serve --port=8090
```

To run the **Gateway** separately:

```bash
cd gateway
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan serve --port=8081
```

---

## Adding a Custom Entity

Add a single entry in `sync-center/config/sync.php`:

```php
'invoices' => [
    'label' => 'Invoices',
    'description' => 'Customer invoices linked to orders.',
    'icon' => 'layers',
    'accent' => 'bg-teal-600',
    'source_table' => 'invoices',
    'source_key' => 'id',
    'key_type' => 'int',
    'updated_at_column' => 'updated_at',
    'target_resource' => 'invoices',
    'depends_on' => ['orders'],
    'order' => 60,
    'external_key' => ['from' => ['id'], 'prefix' => 'inv'],
    'field_map' => [
        'id' => ['from' => ['id'], 'cast' => 'int'],
        'order_id' => ['from' => ['order_id'], 'cast' => 'int'],
        'amount' => ['from' => ['total', 'amount'], 'cast' => 'float'],
        'issued_at' => ['from' => ['issued_at'], 'cast' => 'date'],
    ],
    'parent_refs' => [
        'orders' => ['field' => 'order_id', 'prefix' => 'ord'],
    ],
],
```

Need custom PHP transformations? Add `'mapper_class' => App\Services\Sync\Mappers\YourCustomMapper::class` implementing `RecordMapperInterface`.

Mirror the table definition in `gateway/config/gateway.php` when using `SYNC_SOURCE_DRIVER=gateway`.

---

## Adapting SyncDeck to Your Own Project

You only need to update **3 places** to connect SyncDeck to your own database and API:

1. **`gateway/config/gateway.php`** - replace the 5 E-Commerce demo entries under `entities` with your read-only source tables (`table`, `key`, `key_type`, `updated_at_column`, `fields`, optional `where` filter).
2. **`sync-center/config/sync.php`** - mirror the same entity keys with your `depends_on` DAG order, `external_key` format/prefix, `field_map` (renames, fallbacks, casts, defaults), and optional `parent_refs`. For complex PHP transforms, implement `RecordMapperInterface` and set `'mapper_class'`.
3. **`.env` (or `docker-compose.yml`)** - set `SOURCE_DB_DRIVER` (`pgsql`, `mysql`, `mariadb`, `sqlite`, `sqlsrv`), credentials, `GATEWAY_TOKEN`, and `TARGET_API_BASE_URL` (replace `mock` with your production API URL).

> **Keep `SYNC_DEMO_TABLES_ENABLED=false` and `SYNC_DEMO_SIMULATOR_ENABLED=false` in production.**

---

## Target REST API Contract

When switching from `TARGET_API_BASE_URL=mock` to your own backend, implement these 5 Bearer-authenticated endpoints (see `sync-center/app/Services/Sync/Writers/TargetApiWriter.php`):

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `POST` | `/api/sync/ingest/{entity}` | Upsert batch (`{ records: [...] }`) or single record; return `{ processed_count, skipped_count, failed_count, results }` |
| `POST` | `/api/sync/existing-keys/{entity}` | Accept `{ keys: [...] }`, return `{ existing_keys: [...] }` (used when `SYNC_UPSERT_EXISTING_RECORDS=false`) |
| `GET` | `/api/sync/remote-state` | Return `{ state: { entity: count, ... } }` for dashboard comparison |
| `GET` | `/api/sync/export/external-keys/{entity}?since=` | Return `{ external_keys: [...], watermark, timestamp_column }` for reconciliation |
| `POST` | `/api/sync/rollback-run` | Delete `{ synced_external_keys: { entity: [...] } }` and return `{ deleted_by_entity, skipped_by_entity, errors_by_entity }` |

---

## Understanding Record Statuses (Logs)

| Status | Meaning |
| :--- | :--- |
| `sent` | Delivered and stored/updated in the Target Store (tracked for rollback). |
| `skipped_existing` | Skipped by SyncDeck *before sending* because `external_key` already exists in Target and `SYNC_UPSERT_EXISTING_RECORDS=false` (insert-only mode). |
| `skipped_target` | Returned as `status: "skipped"` by Target API (for example, a child row whose parent key in `_parent_keys` does not exist yet), or a queued restore row deleted from Source. |
| `failed` | Hard error returned by Target API; logged in `sync_failures` with full payload. |
| `deleted` | Manually removed from Target via **Logs → Remove** or rolled back; queued in `sync_manual_deletions` for automatic restore on the next sync. |

---

## Database Browser & Demo Playground

- **Database Browser (`/sync/database`)**: TablePlus/phpMyAdmin-style view showing all tables in both **Primary Source DB** (raw SQL columns + `Synced`/`Pending` filter + search) and **Target Store** (flattened relational columns + JSON row inspector).
- **Interactive Demo Playground**: When `SYNC_DEMO_SIMULATOR_ENABLED=true` (enabled in Docker demo), Step 1 provides **Insert Sample Order** (uses a separate `demo_source_write` connection while keeping the Gateway strictly read-only) and displays the exact SQL executed. Step 3 provides **Reset DB** to wipe only the Mock Target & watermarks for repeatable testing.

---

## Artisan Commands Reference

| Command | Purpose |
| :--- | :--- |
| `php artisan migrate --seed` | Run migrations and seed E-Commerce demo tables (when `SYNC_DEMO_TABLES_ENABLED=true`) |
| `php artisan sync:run-schedule` | Queue a scheduled delta sync run (invoked by Laravel Scheduler) |
| `php artisan schedule:work` | Run the cron scheduler continuously (`SYNC_SCHEDULE_CRON`) |
| `php artisan sync:poll` | Near real-time delta polling loop (use `--once` for a single check) |
| `php artisan sync:run-single {runId}` | Execute a single sync run in foreground (used by background launcher) |
| `php artisan queue:work` | Process queued sync jobs when `SYNC_USE_LARAVEL_QUEUE=true` |

---

## Scheduling & Near Real-Time Polling

| Mode | Configuration | Command |
| :--- | :--- | :--- |
| **Manual** | `SYNC_SCHEDULE_MODE=manual` | Trigger from Dashboard or `POST /api/sync/runs` |
| **Scheduled (Default)** | `SYNC_SCHEDULE_MODE=scheduled`, `SYNC_SCHEDULE_CRON="*/15 * * * *"` | `php artisan schedule:work` |
| **Near Real-Time Polling** | `SYNC_SCHEDULE_MODE=realtime`, `SYNC_POLL_INTERVAL_SECONDS=10` | `php artisan sync:poll` |

---

## Gateway API Reference

All endpoints except `/health` require `Authorization: Bearer <GATEWAY_TOKEN>` and an allowlisted IP (`GATEWAY_ALLOWED_IPS`).

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/gateway/health` | Service health check |
| `GET` | `/api/gateway/states` | Row counts, pending deltas, and watermarks for all entities |
| `GET` | `/api/gateway/state/{entity}` | State snapshot for a single entity |
| `GET` | `/api/gateway/export/{entity}?since_key=&since_ts=&limit=` | Incremental delta export with SHA-256 checksum |
| `GET` | `/api/gateway/summary` | Export run statistics and offsets |
| `GET` | `/api/gateway/runs/{runId}/events` | Audit events for a gateway export run |

---

## Running Tests

```bash
cd gateway && php artisan test
cd ../sync-center && php artisan test
```

---

## License

Released under the [MIT License](LICENSE).
