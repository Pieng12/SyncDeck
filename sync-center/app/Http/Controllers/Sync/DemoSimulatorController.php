<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Opt-in demo helper endpoints (disabled in production by default):
 *   - `simulateOrder()`: inserts 1 sample order + order_item into PostgreSQL using
 *     a separate `demo_source_write` connection so the Gateway stays 100% read-only.
 *   - `resetTarget()`:   clears the built-in Mock Target store, watermarks, and run
 *     history so reviewers can repeat fresh syncs without touching Source DB.
 */
class DemoSimulatorController extends Controller
{
    public function simulateOrder(): JsonResponse
    {
        if (!(bool) config('sync.demo_simulator_enabled', false)) {
            return response()->json([
                'message' => 'Demo simulator is disabled. Set SYNC_DEMO_SIMULATOR_ENABLED=true to enable.',
            ], 403);
        }

        $connName = (string) config('sync.demo_write_connection', 'demo_source_write');

        try {
            $db = DB::connection($connName);
            $customer = $db->table('customers')->inRandomOrder()->first();
            $product = $db->table('products')->inRandomOrder()->first();

            if (!$customer || !$product) {
                return response()->json([
                    'message' => 'Source database must contain at least one customer and one product to simulate an order.',
                ], 422);
            }

            $now = now();
            $nowStr = $now->format('Y-m-d H:i:s');
            $orderNumber = 'ORD-LIVE-'.strtoupper(Str::random(6));
            $quantity = random_int(1, 3);
            $unitPrice = round((float) $product->price, 2);
            $subtotal = round($unitPrice * $quantity, 2);

            $orderId = $db->table('orders')->insertGetId([
                'customer_id' => $customer->id,
                'order_number' => $orderNumber,
                'status' => 'paid',
                'total_amount' => $subtotal,
                'ordered_at' => $nowStr,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ]);

            $orderItemId = $db->table('order_items')->insertGetId([
                'order_id' => $orderId,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ]);

            // Invalidate source state cache so the dashboard reflects the new delta immediately
            $sourceDriver = (string) config('sync.source_driver', 'gateway');
            $sourceConn = (string) config('sync.source_connection', 'source_readonly');
            Cache::forget('sync:source_state:'.md5($sourceDriver.':'.$sourceConn));

            $executedSql = [
                sprintf(
                    "INSERT INTO orders (customer_id, order_number, status, total_amount, ordered_at) VALUES (%d, '%s', 'paid', %.2f, '%s'); -- id = %d",
                    (int) $customer->id,
                    $orderNumber,
                    $subtotal,
                    $nowStr,
                    (int) $orderId,
                ),
                sprintf(
                    'INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal) VALUES (%d, %d, %d, %.2f, %.2f); -- id = %d',
                    (int) $orderId,
                    (int) $product->id,
                    $quantity,
                    $unitPrice,
                    $subtotal,
                    (int) $orderItemId,
                ),
            ];

            $terminalCommand = sprintf(
                "docker exec -it syncdeck-source-pg psql -U postgres -d syncdeck_source -c \"INSERT INTO orders (customer_id, order_number, status, total_amount, ordered_at) VALUES (%d, '%s', 'paid', %.2f, NOW());\"",
                (int) $customer->id,
                'ORD-CLI-'.strtoupper(Str::random(4)),
                $subtotal,
            );

            return response()->json([
                'ok' => true,
                'order_id' => (int) $orderId,
                'order_item_id' => (int) $orderItemId,
                'order_number' => $orderNumber,
                'customer_name' => (string) $customer->name,
                'product_name' => (string) $product->name,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_amount' => $subtotal,
                'executed_sql' => $executedSql,
                'terminal_command' => $terminalCommand,
            ]);
        } catch (Throwable $exception) {
            return response()->json([
                'message' => 'Failed to simulate order in source database: '.$exception->getMessage(),
            ], 500);
        }
    }

    public function resetTarget(TargetApiWriter $writer): JsonResponse
    {
        if (!$writer->usingMockTarget()) {
            return response()->json([
                'message' => 'Reset target is only available when using the built-in Mock Target store.',
            ], 403);
        }

        try {
            $tables = [
                'sync_mock_ingests',
                'sync_offsets',
                'sync_manual_deletions',
                'sync_comparison_offsets',
                'sync_comparison_logs',
                'sync_record_logs',
                'sync_failures',
                'sync_runs',
            ];

            foreach ($tables as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }

            Cache::flush();

            return response()->json([
                'ok' => true,
                'message' => 'Target store and sync watermarks cleared. Ready for a fresh sync.',
            ]);
        } catch (Throwable $exception) {
            return response()->json([
                'message' => 'Failed to reset target store: '.$exception->getMessage(),
            ], 500);
        }
    }
}
