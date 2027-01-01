<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RemoteStateChecker
{
    protected string $remoteUrl;
    protected string $ingestKey;
    protected int $cacheTtlMinutes = 5;
    protected ?array $lastError = null;

    public function __construct(
        private readonly MockTargetService $mockTarget,
    ) {
        $this->remoteUrl = rtrim((string) config('sync.target_api.base_url', 'mock'), '/');
        $this->ingestKey = (string) (config('sync.target_api.token') ?? '');
    }

    public function getRemoteState(bool $fresh = false): ?array
    {
        $this->lastError = null;
        $normalized = strtolower($this->remoteUrl);
        $appUrl = strtolower(rtrim((string) config('app.url'), '/'));

        $usingMock = in_array($normalized, ['', 'mock', 'local'], true)
            || ($appUrl !== '' && $normalized === $appUrl && app()->environment(['local', 'testing']));

        if ($usingMock) {
            $data = $this->mockTarget->remoteState();

            return $data['state'] ?? [];
        }

        $cacheKey = 'sync:remote_state:'.md5($this->remoteUrl);

        if (!$fresh && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        if ($this->remoteUrl === '' || $this->ingestKey === '') {
            $this->lastError = $this->buildError(
                code: 'missing_target_api_config',
                title: 'Target API configuration is incomplete',
                detail: 'TARGET_API_BASE_URL or TARGET_API_TOKEN is empty.',
                suggestions: [
                    'Set TARGET_API_BASE_URL=mock for local demo mode, or configure your external API URL.',
                    'Set TARGET_API_TOKEN to authenticate against your target ingest API.',
                ],
            );

            return null;
        }

        $url = $fresh
            ? "{$this->remoteUrl}/api/sync/remote-state?fresh=1"
            : "{$this->remoteUrl}/api/sync/remote-state";

        try {
            $response = Http::withToken($this->ingestKey)
                ->timeout(10)
                ->withHeaders($fresh ? ['Cache-Control' => 'no-cache'] : [])
                ->get($url);

            if ($response->successful()) {
                $data = $response->json();
                if (is_array($data)) {
                    $payload = (array) ($data['state'] ?? []);
                    Cache::put($cacheKey, $payload, now()->addMinutes($this->cacheTtlMinutes));

                    return $payload;
                }
            }

            $this->lastError = $this->httpError(
                url: $url,
                status: $response->status(),
                body: $response->body(),
            );
        } catch (\Throwable $e) {
            $this->lastError = $this->buildError(
                code: 'target_api_connection_error',
                title: 'Unable to connect to Target API',
                detail: $e->getMessage(),
                suggestions: [
                    'Ensure TARGET_API_BASE_URL is reachable and the target service is running.',
                    'Check DNS, firewall, VPN, or Docker network settings.',
                ],
                context: ['url' => $url],
            );
            Log::warning('Failed to fetch remote state: '.$e->getMessage());
        }

        return null;
    }

    public function lastError(): ?array
    {
        return $this->lastError;
    }

    public function compareWithLocal(string $entity, int $localCount): array
    {
        $remoteState = $this->getRemoteState();
        if (!$remoteState) {
            return [
                'entity' => $entity,
                'local_count' => $localCount,
                'remote_count' => null,
                'comparison' => 'unknown',
            ];
        }

        $remoteCount = $this->resolveRemoteCount($remoteState, $entity);
        if ($remoteCount === null) {
            return [
                'entity' => $entity,
                'local_count' => $localCount,
                'remote_count' => null,
                'comparison' => 'unknown',
            ];
        }

        $comparison = $localCount === $remoteCount ? 'equal' : ($localCount > $remoteCount ? 'local_ahead' : 'remote_ahead');

        return [
            'entity' => $entity,
            'local_count' => $localCount,
            'remote_count' => $remoteCount,
            'comparison' => $comparison,
            'will_sync' => $localCount > $remoteCount,
        ];
    }

    private function resolveRemoteCount(array $remoteState, string $entity): ?int
    {
        $candidates = [$entity, $entity.'s'];
        if (str_ends_with($entity, 's')) {
            $candidates[] = substr($entity, 0, -1);
        }
        $candidates[] = str_replace('_', '', $entity);

        foreach ($candidates as $key) {
            if (isset($remoteState[$key]) && is_numeric($remoteState[$key])) {
                return (int) $remoteState[$key];
            }
        }

        return null;
    }

    private function httpError(string $url, int $status, string $body): array
    {
        $suggestions = match ($status) {
            401 => ['Target API token is invalid or missing. Verify TARGET_API_TOKEN.'],
            403 => ['Request was forbidden by the target API. Check IP allowlist and auth middleware.'],
            404 => ['Endpoint /api/sync/remote-state was not found. Check TARGET_API_BASE_URL.'],
            429 => ['Rate limit exceeded on target API. Wait before retrying.'],
            500, 502, 503, 504 => ['Target API returned a server error. Inspect target service logs.'],
            default => ['Check HTTP status, token, base URL, and target logs.'],
        };

        return $this->buildError(
            code: 'target_api_http_error',
            title: 'Target API rejected the status request',
            detail: 'HTTP '.$status.' while calling Target API.',
            suggestions: $suggestions,
            context: [
                'url' => $url,
                'http_status' => $status,
                'response' => Str::limit($body, 800),
            ],
        );
    }

    private function buildError(string $code, string $title, string $detail, array $suggestions = [], array $context = []): array
    {
        return [
            'code' => $code,
            'title' => $title,
            'detail' => $detail,
            'suggestions' => $suggestions,
            'context' => $context,
            'checked_at' => now()->toIso8601String(),
        ];
    }
}
