<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSyncAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('sync_auth.enabled', true)) {
            return $next($request);
        }

        if ($request->session()->get('sync_auth_authenticated') === true) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return new JsonResponse([
                'message' => 'Unauthorized. Please sign in to access SyncDeck.',
            ], 401);
        }

        return redirect()->route('sync.signin');
    }
}
