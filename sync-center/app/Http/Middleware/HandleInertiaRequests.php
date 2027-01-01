<?php

namespace App\Http\Middleware;

use App\Models\Sync\SyncRun;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                'syncUser' => fn () => $request->session()->get('sync_auth_user'),
            ],
            'syncOperatorKey' => app()->environment('local') ? config('sync.operator_key') : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'latestSyncRun' => fn () => $this->safeLatestSyncRun(),
        ];
    }

    private function safeLatestSyncRun(): ?SyncRun
    {
        try {
            return SyncRun::query()
                ->latest('id')
                ->first(['id', 'status', 'entity', 'triggered_by', 'started_at', 'finished_at', 'source_count', 'upserted_count', 'failed_count']);
        } catch (\Throwable) {
            return null;
        }
    }
}
