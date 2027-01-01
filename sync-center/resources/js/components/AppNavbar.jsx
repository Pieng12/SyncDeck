import { Link, router } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { Button } from '@/components/ui/button';

export default function AppNavbar({
    active = 'dashboard',
    appName = 'SyncDeck',
    operatorName = 'Operator',
    pipeline = null,
    scheduleMode = null,
    scheduleCron = null,
    pollIntervalSeconds = null,
    onRefresh = null,
    isRefreshing = false,
}) {
    const gatewayEnabled = Boolean(pipeline?.gateway?.enabled);
    const gatewayHealthy = Boolean(pipeline?.gateway?.healthy);

    return (
        <header className="sticky top-0 z-30 border-b border-slate-200 bg-white">
            <div className="mx-auto flex h-16 max-w-7xl items-center justify-between gap-4 px-4 md:px-6">
                <div className="flex min-w-0 items-center gap-6">
                    <Link href="/sync" className="flex shrink-0 items-center gap-2.5">
                        <span className="inline-flex h-8 w-8 items-center justify-center rounded-md bg-slate-900 text-xs font-bold tracking-tight text-white">
                            SD
                        </span>
                        <span className="text-base font-bold tracking-tight text-slate-900">
                            {appName || 'SyncDeck'}
                        </span>
                    </Link>

                    <nav className="flex items-center gap-1">
                        <Link
                            href="/sync"
                            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
                                active === 'dashboard'
                                    ? 'bg-slate-900 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                            }`}
                        >
                            Dashboard
                        </Link>
                        <Link
                            href="/sync/database"
                            className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
                                active === 'database'
                                    ? 'bg-slate-900 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                            }`}
                        >
                            Database Browser
                        </Link>
                    </nav>

                    {pipeline && (
                        <div className="hidden items-center gap-2 border-l border-slate-200 pl-5 text-xs text-slate-600 xl:flex">
                            <span
                                className={`h-2 w-2 rounded-full ${
                                    !gatewayEnabled || gatewayHealthy ? 'bg-emerald-500' : 'bg-red-500'
                                }`}
                            />
                            <span className="font-medium text-slate-800">
                                {gatewayEnabled
                                    ? gatewayHealthy
                                        ? `Gateway online${pipeline.gateway?.latency_ms != null ? ` · ${pipeline.gateway.latency_ms}ms` : ''}`
                                        : 'Gateway offline'
                                    : 'Direct DB'}
                            </span>
                            {scheduleMode && (
                                <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] text-slate-600">
                                    {scheduleMode === 'realtime'
                                        ? `poll ${pollIntervalSeconds}s`
                                        : scheduleMode === 'scheduled'
                                          ? scheduleCron
                                          : 'manual'}
                                </span>
                            )}
                        </div>
                    )}
                </div>

                <div className="flex shrink-0 items-center gap-2">
                    <span className="hidden pr-2 text-xs font-medium text-slate-500 md:inline">
                        {operatorName}
                    </span>
                    {onRefresh && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={onRefresh}
                            disabled={isRefreshing}
                        >
                            <RefreshCw className={isRefreshing ? 'h-3.5 w-3.5 animate-spin' : 'h-3.5 w-3.5'} />
                            Refresh
                        </Button>
                    )}
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => router.post('/signout')}
                    >
                        Sign Out
                    </Button>
                </div>
            </div>
        </header>
    );
}
