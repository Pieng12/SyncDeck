<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\MockTargetService;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

class SyncMetaController extends Controller
{
    public function __construct(
        private readonly TargetApiWriter $writer,
        private readonly MockTargetService $mockTarget,
    ) {
    }

    public function summary(): JsonResponse
    {
        $entitiesConfig = (array) config('sync.entities', []);
        $dependentsMap = [];

        foreach ($entitiesConfig as $key => $cfg) {
            foreach ((array) ($cfg['depends_on'] ?? []) as $parent) {
                $dependentsMap[(string) $parent][] = (string) $key;
            }
        }

        $entitiesSchema = [];
        foreach ($entitiesConfig as $key => $cfg) {
            $entityKey = (string) $key;
            $entitiesSchema[] = [
                'key' => $entityKey,
                'label' => (string) ($cfg['label'] ?? ucfirst(str_replace('_', ' ', $entityKey))),
                'description' => (string) ($cfg['description'] ?? ''),
                'icon' => (string) ($cfg['icon'] ?? 'database'),
                'accent' => (string) ($cfg['accent'] ?? 'bg-sky-600'),
                'source_table' => (string) ($cfg['source_table'] ?? $entityKey),
                'source_key' => (string) ($cfg['source_key'] ?? 'id'),
                'target_resource' => (string) ($cfg['target_resource'] ?? $entityKey),
                'depends_on' => array_values(array_filter((array) ($cfg['depends_on'] ?? []), 'is_string')),
                'dependents' => array_values(array_unique($dependentsMap[$entityKey] ?? [])),
                'is_parent' => !empty($dependentsMap[$entityKey]),
                'order' => (int) ($cfg['order'] ?? 100),
            ];
        }

        usort($entitiesSchema, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        $targetSummary = null;
        if ($this->writer->usingMockTarget()) {
            $targetSummary = $this->mockTarget->metaSummary();
        } else {
            $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
            $token = (string) config('sync.target_api.token');

            if ($baseUrl !== '' && $token !== '') {
                try {
                    $response = Http::withToken($token)
                        ->timeout((int) config('sync.target_api.timeout_seconds', 30))
                        ->get($baseUrl.'/api/sync/meta-summary', ['max_rows' => 200]);

                    if ($response->successful()) {
                        $targetSummary = $response->json();
                    }
                } catch (\Throwable) {
                    $targetSummary = null;
                }
            }
        }

        $pipeline = $this->buildPipelineProvenance();

        return response()->json([
            'app_name' => (string) config('app.name', 'SyncDeck'),
            'source_driver' => (string) config('sync.source_driver', 'gateway'),
            'target_mode' => $this->writer->usingMockTarget() ? 'mock' : 'remote',
            'schedule_mode' => (string) config('sync.schedule_mode', 'scheduled'),
            'schedule_cron' => (string) config('sync.schedule_cron', '*/15 * * * *'),
            'poll_interval_seconds' => (int) config('sync.poll_interval_seconds', 10),
            'pipeline' => $pipeline,
            'entities_schema' => $entitiesSchema,
            'target_summary' => $targetSummary,
        ]);
    }

    private function buildPipelineProvenance(): array
    {
        $sourceDriver = (string) config('sync.source_driver', 'gateway');
        $gatewayBaseUrl = rtrim((string) config('sync.gateway.base_url', ''), '/');
        $usingMock = $this->writer->usingMockTarget();

        $sourceInfo = [
            'driver' => 'unknown',
            'host' => '',
            'port' => null,
            'database' => '',
            'read_only' => true,
        ];

        $gatewayInfo = [
            'enabled' => $sourceDriver === 'gateway',
            'url' => $gatewayBaseUrl,
            'healthy' => false,
            'latency_ms' => null,
        ];

        if ($sourceDriver === 'gateway' && $gatewayBaseUrl !== '') {
            $startedAt = microtime(true);
            try {
                $response = Http::timeout(3)
                    ->acceptJson()
                    ->get($gatewayBaseUrl.'/api/gateway/health');

                $gatewayInfo['latency_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
                if ($response->successful()) {
                    $gatewayInfo['healthy'] = true;
                    $remoteSource = (array) $response->json('source', []);
                    $sourceInfo = [
                        'driver' => (string) ($remoteSource['driver'] ?? 'unknown'),
                        'host' => (string) ($remoteSource['host'] ?? ''),
                        'port' => isset($remoteSource['port']) ? (string) $remoteSource['port'] : null,
                        'database' => (string) ($remoteSource['database'] ?? ''),
                        'read_only' => (bool) ($remoteSource['read_only'] ?? true),
                    ];
                }
            } catch (\Throwable) {
                $gatewayInfo['healthy'] = false;
                $gatewayInfo['latency_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            }
        } else {
            $connName = (string) config('sync.source_connection', 'source_readonly');
            $connCfg = (array) config("database.connections.{$connName}", []);
            $driver = (string) ($connCfg['driver'] ?? 'unknown');
            $sourceInfo = [
                'driver' => $driver,
                'host' => (string) ($connCfg['host'] ?? ($driver === 'sqlite' ? 'local-file' : '')),
                'port' => isset($connCfg['port']) ? (string) $connCfg['port'] : null,
                'database' => (string) ($connCfg['database'] ?? ''),
                'read_only' => true,
            ];
        }

        return [
            'source' => $sourceInfo,
            'gateway' => $gatewayInfo,
            'target' => [
                'mode' => $usingMock ? 'mock' : 'remote',
                'label' => $usingMock ? 'Built-in Mock Store' : 'Remote REST API',
                'base_url' => $usingMock ? 'internal://sync_mock_ingests' : rtrim((string) config('sync.target_api.base_url'), '/'),
            ],
            'demo_simulator_enabled' => (bool) config('sync.demo_simulator_enabled', false),
        ];
    }
}
