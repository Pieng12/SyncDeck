<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Security Layer 3 (optional): Replay-attack protection enabled via
 * `GATEWAY_REPLAY_ENABLED=true`. Verifies:
 *   1. `X-Sync-Timestamp` is within `GATEWAY_MAX_SKEW_SECONDS`.
 *   2. `X-Sync-Signature` matches HMAC-SHA256(`timestamp|nonce`, `GATEWAY_SIGNING_KEY`).
 *   3. `X-Sync-Nonce` has not been seen within `GATEWAY_NONCE_TTL_SECONDS`.
 */
class EnsureFreshRequest
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (!(bool) config('gateway.replay_protection.enabled', false)) {
            return $next($request);
        }

        $timestampHeader = (string) $request->header('X-Sync-Timestamp', '');
        $nonce = (string) $request->header('X-Sync-Nonce', '');
        $signature = (string) $request->header('X-Sync-Signature', '');

        if ($timestampHeader === '' || $nonce === '') {
            return new JsonResponse([
                'message' => 'Missing replay-protection headers.',
            ], 401);
        }

        if (!ctype_digit($timestampHeader)) {
            return new JsonResponse([
                'message' => 'Invalid timestamp format.',
            ], 401);
        }

        $timestamp = (int) $timestampHeader;
        $now = now()->timestamp;
        $maxSkew = max(30, (int) config('gateway.replay_protection.max_skew_seconds', 300));

        if (abs($now - $timestamp) > $maxSkew) {
            return new JsonResponse([
                'message' => 'Request expired or clock skew too high.',
            ], 401);
        }

        $signingKey = (string) config('gateway.replay_protection.signing_key', '');
        if ($signingKey !== '') {
            if ($signature === '') {
                return new JsonResponse([
                    'message' => 'Missing signature header.',
                ], 401);
            }

            $payload = $timestampHeader.'|'.$nonce;
            $expected = hash_hmac('sha256', $payload, $signingKey);

            if (!hash_equals($expected, $signature)) {
                return new JsonResponse([
                    'message' => 'Invalid request signature.',
                ], 401);
            }
        }

        $ttl = max(30, (int) config('gateway.replay_protection.nonce_ttl_seconds', 300));
        $cacheKey = 'gateway_nonce:'.$nonce;

        if (Cache::has($cacheKey)) {
            return new JsonResponse([
                'message' => 'Replay detected.',
            ], 409);
        }

        Cache::put($cacheKey, true, now()->addSeconds($ttl));

        return $next($request);
    }
}
