<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Security Layer 2: Restricts access to IPs listed in `GATEWAY_ALLOWED_IPS`
 * (comma-separated). Set `GATEWAY_ALLOWED_IPS=*` only behind a private
 * network, VPN, or Docker bridge.
 */
class EnsureAllowedIp
{
    public function handle(Request $request, Closure $next): mixed
    {
        $allowed = (array) config('gateway.allowed_ips', []);
        $requestIp = (string) ($request->ip() ?? '');

        if (in_array('*', $allowed, true)) {
            return $next($request);
        }

        if ($requestIp === '' || !in_array($requestIp, $allowed, true)) {
            return new JsonResponse([
                'message' => 'Forbidden for this IP address.',
                'ip' => $requestIp,
            ], 403);
        }

        return $next($request);
    }
}
