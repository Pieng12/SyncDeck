<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Security Layer 1: Validates the shared Bearer token configured via
 * `GATEWAY_TOKEN`. Uses constant-time `hash_equals()` comparison to prevent
 * timing attacks. Returns 503 if the server token is unset.
 */
class EnsureGatewayToken
{
    public function handle(Request $request, Closure $next): mixed
    {
        $expected = (string) config('gateway.auth_token', '');
        $actual = (string) ($request->bearerToken() ?? '');

        if ($expected === '') {
            return new JsonResponse([
                'message' => 'Gateway token is not configured.',
            ], 503);
        }

        if ($actual === '' || !hash_equals($expected, $actual)) {
            return new JsonResponse([
                'message' => 'Unauthorized.',
            ], 401);
        }

        return $next($request);
    }
}
