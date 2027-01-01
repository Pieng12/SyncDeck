import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { Head, usePage } from '@inertiajs/react';
import { Copy, Search, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import AppNavbar from '@/components/AppNavbar';
import ComparisonReport from '@/components/ComparisonReport';
import DataExplorerModal from '@/components/DataExplorerModal';
import ConfirmDialog from '@/components/ConfirmDialog';
import ToastContainer from '@/components/ToastContainer';

const STATUS_TONE = {
    queued: 'muted',
    running: 'warning',
    paused: 'warning',
    succeeded: 'success',
    partial: 'warning',
    failed: 'danger',
    rolling_back: 'warning',
    rolled_back: 'muted',
    rolled_back_partial: 'warning',
};

const STATUS_LABEL = {
    queued: 'Queued',
    running: 'Running',
    paused: 'Paused',
    succeeded: 'Succeeded',
    partial: 'Partial',
    failed: 'Failed',
    rolling_back: 'Rolling Back',
    rolled_back: 'Rolled Back',
    rolled_back_partial: 'Partial Rollback',
};

function formatDateTime(value) {
    if (!value) return '-';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return String(value);
    return date.toLocaleString();
}

function ErrorAlert({ label, detail }) {
    if (!detail) return null;
    const suggestions = Array.isArray(detail.suggestions) ? detail.suggestions : [];

    return (
        <div className="rounded-xl border border-red-300 bg-red-50 px-5 py-4 text-sm text-red-950">
            <p className="font-bold">
                {label}: {detail.title ?? 'Connection error'}
            </p>
            <p className="mt-1 text-xs text-red-800">{detail.detail}</p>
            {suggestions.length > 0 && (
                <ul className="mt-2 list-disc space-y-0.5 pl-5 text-xs text-red-800">
                    {suggestions.map((item, idx) => (
                        <li key={idx}>{item}</li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export default function SyncDashboard() {
    const { auth, appName, syncOperatorKey } = usePage().props;
    const operatorName = auth?.syncUser?.name ?? 'Operator';

    const [meta, setMeta] = useState(null);
    const [activeRun, setActiveRun] = useState(null);
    const [latestRunsByEntity, setLatestRunsByEntity] = useState({});
    const [history, setHistory] = useState([]);
    const [sourceState, setSourceState] = useState(null);
    const [sourceError, setSourceError] = useState(null);
    const [targetState, setTargetState] = useState(null);
    const [targetError, setTargetError] = useState(null);

    const [isRefreshing, setIsRefreshing] = useState(false);
    const [isStarting, setIsStarting] = useState(false);
    const [toasts, setToasts] = useState([]);
    const [confirmState, setConfirmState] = useState(null);
    const [confirmLoading, setConfirmLoading] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');

    const [selectedRunId, setSelectedRunId] = useState(null);
    const [runDetails, setRunDetails] = useState(null);
    const [detailsLoading, setDetailsLoading] = useState(false);
    const [logStatusFilter, setLogStatusFilter] = useState('all');

    const [explorerEntity, setExplorerEntity] = useState(null);
    const [isSimulating, setIsSimulating] = useState(false);
    const [lastSimulation, setLastSimulation] = useState(null);
    const [copiedKey, setCopiedKey] = useState('');

    const pollTimerRef = useRef(null);
    const logsSectionRef = useRef(null);

    const pushToast = useCallback(({ tone = 'info', title, message }) => {
        const id = `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;
        setToasts((prev) => [...prev.slice(-3), { id, tone, title, message }]);
        window.setTimeout(() => {
            setToasts((prev) => prev.filter((item) => item.id !== id));
        }, 5000);
    }, []);

    const dismissToast = useCallback((id) => {
        setToasts((prev) => prev.filter((item) => item.id !== id));
    }, []);

    const authHeaders = useMemo(() => {
        if (!syncOperatorKey) return {};
        return { 'X-Sync-Operator-Key': syncOperatorKey };
    }, [syncOperatorKey]);

    const entitiesSchema = useMemo(() => {
        return Array.isArray(meta?.entities_schema) ? meta.entities_schema : [];
    }, [meta]);

    const entitiesByKey = useMemo(() => {
        const map = {};
        entitiesSchema.forEach((entity) => {
            map[entity.key] = entity;
        });
        return map;
    }, [entitiesSchema]);

    const fetchAll = useCallback(async (fresh = false) => {
        setIsRefreshing(true);
        try {
            const [metaRes, overviewRes, historyRes] = await Promise.all([
                axios.get('/sync/meta-summary'),
                axios.get('/sync/runs/overview'),
                axios.get('/sync/runs/history'),
            ]);

            setMeta(metaRes.data ?? null);
            setActiveRun(overviewRes.data?.active_run ?? null);
            setLatestRunsByEntity(overviewRes.data?.latest_runs ?? {});
            setHistory(Array.isArray(historyRes.data?.data) ? historyRes.data.data : []);

            const [srcRes, tgtRes] = await Promise.allSettled([
                axios.get(`/sync/offline-state${fresh ? '?fresh=1' : ''}`),
                axios.get(`/sync/remote-state${fresh ? '?fresh=1' : ''}`),
            ]);

            if (srcRes.status === 'fulfilled' && srcRes.value.data?.ok) {
                setSourceState(srcRes.value.data.offline_state);
                setSourceError(null);
            } else {
                setSourceError(
                    srcRes.status === 'rejected'
                        ? srcRes.reason?.response?.data?.error ?? {
                              title: 'Unable to fetch source state',
                              detail: srcRes.reason?.message ?? 'Unknown error',
                          }
                        : srcRes.value.data?.error ?? null,
                );
            }

            if (tgtRes.status === 'fulfilled' && tgtRes.value.data?.ok) {
                setTargetState(tgtRes.value.data.remote_state);
                setTargetError(null);
            } else {
                setTargetError(
                    tgtRes.status === 'rejected'
                        ? tgtRes.reason?.response?.data?.error ?? {
                              title: 'Unable to fetch target state',
                              detail: tgtRes.reason?.message ?? 'Unknown error',
                          }
                        : tgtRes.value.data?.error ?? null,
                );
            }
        } catch (error) {
            pushToast({
                tone: 'error',
                title: 'Refresh failed',
                message: error?.response?.data?.message ?? 'Failed to refresh dashboard data.',
            });
        } finally {
            setIsRefreshing(false);
        }
    }, [pushToast]);

    const fetchRunDetails = useCallback(
        async (runId, shouldScroll = false) => {
            if (!runId) return;
            setDetailsLoading(true);
            setSelectedRunId(runId);

            if (shouldScroll) {
                window.setTimeout(() => {
                    logsSectionRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }, 60);
            }

            try {
                const response = await axios.get(`/sync/runs/${runId}/details`);
                setRunDetails(response.data);
                if (shouldScroll) {
                    window.setTimeout(() => {
                        logsSectionRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }, 80);
                }
            } catch (error) {
                pushToast({
                    tone: 'error',
                    title: 'Failed to load logs',
                    message: error?.response?.data?.message ?? 'Unable to load run details.',
                });
                setRunDetails(null);
            } finally {
                setDetailsLoading(false);
            }
        },
        [pushToast],
    );

    useEffect(() => {
        fetchAll(false);
    }, [fetchAll]);

    useEffect(() => {
        if (activeRun && ['queued', 'running', 'rolling_back'].includes(activeRun.status)) {
            pollTimerRef.current = window.setInterval(() => {
                fetchAll(true);
            }, 2500);
        }
        return () => {
            if (pollTimerRef.current) {
                window.clearInterval(pollTimerRef.current);
                pollTimerRef.current = null;
            }
        };
    }, [activeRun, fetchAll]);

    const startSync = async (entity = 'all', force = false) => {
        setIsStarting(true);
        try {
            const response = await axios.post(
                '/sync/runs',
                { entity, force, triggered_by: operatorName },
                { headers: authHeaders },
            );
            pushToast({
                tone: 'success',
                title: force ? 'Full re-sync started' : 'Sync started',
                message:
                    response.data?.message ??
                    (force ? `Re-syncing all records for '${entity}'.` : `Syncing new changes for '${entity}'.`),
            });
            await fetchAll(true);
        } catch (error) {
            pushToast({
                tone: 'error',
                title: 'Sync failed to start',
                message: error?.response?.data?.message ?? 'Failed to start sync run.',
            });
        } finally {
            setIsStarting(false);
        }
    };

    const executeRunAction = async (runId, action) => {
        try {
            const response = await axios.post(`/sync/runs/${runId}/${action}`);
            pushToast({
                tone: 'success',
                title: `Run #${runId} updated`,
                message: response.data?.message ?? `Action '${action}' succeeded.`,
            });
            await fetchAll(true);
            if (selectedRunId === runId) {
                await fetchRunDetails(runId, false);
            }
        } catch (error) {
            pushToast({
                tone: 'error',
                title: `Action '${action}' failed`,
                message: error?.response?.data?.message ?? `Unable to ${action} run #${runId}.`,
            });
        }
    };

    const runAction = (runId, action, confirmConfig = null) => {
        if (!confirmConfig) {
            executeRunAction(runId, action);
            return;
        }
        setConfirmState({
            title: confirmConfig.title,
            description: confirmConfig.description,
            confirmLabel: confirmConfig.confirmLabel ?? 'Confirm',
            variant: confirmConfig.variant ?? 'destructive',
            onConfirm: async () => {
                setConfirmLoading(true);
                await executeRunAction(runId, action);
                setConfirmLoading(false);
                setConfirmState(null);
            },
        });
    };

    const rollbackSingleRecord = (runId, entity, externalKey) => {
        setConfirmState({
            title: `Remove ${externalKey}?`,
            description:
                'This deletes the record from the Target Store and queues it for automatic restore on the next sync. Your Source DB stays untouched.',
            confirmLabel: 'Remove from Target',
            variant: 'destructive',
            onConfirm: async () => {
                setConfirmLoading(true);
                try {
                    const response = await axios.post('/sync/record/rollback', {
                        run_id: runId,
                        entity,
                        external_key: externalKey,
                    });
                    pushToast({
                        tone: 'success',
                        title: 'Record removed',
                        message: response.data?.message ?? `${externalKey} deleted from Target Store.`,
                    });
                    await fetchAll(true);
                    if (selectedRunId === runId) {
                        await fetchRunDetails(runId, false);
                    }
                } catch (error) {
                    pushToast({
                        tone: 'error',
                        title: 'Removal failed',
                        message: error?.response?.data?.message ?? 'Failed to delete record.',
                    });
                } finally {
                    setConfirmLoading(false);
                    setConfirmState(null);
                }
            },
        });
    };

    const resetTargetDatabase = () => {
        setConfirmState({
            title: 'Reset Target Store?',
            description:
                'This clears all synced records, watermarks, and run history inside the Built-in Mock Target so you can test fresh syncs repeatedly. Your primary PostgreSQL Source DB will NOT be modified.',
            confirmLabel: 'Reset Target DB',
            variant: 'destructive',
            onConfirm: async () => {
                setConfirmLoading(true);
                try {
                    const response = await axios.post('/sync/demo/reset-target');
                    setSelectedRunId(null);
                    setRunDetails(null);
                    setLastSimulation(null);
                    pushToast({
                        tone: 'success',
                        title: 'Target store reset',
                        message: response.data?.message ?? 'Ready for a fresh sync.',
                    });
                    await fetchAll(true);
                } catch (error) {
                    pushToast({
                        tone: 'error',
                        title: 'Reset failed',
                        message: error?.response?.data?.message ?? 'Failed to reset target store.',
                    });
                } finally {
                    setConfirmLoading(false);
                    setConfirmState(null);
                }
            },
        });
    };

    const simulateNewOrder = async () => {
        setIsSimulating(true);
        try {
            const response = await axios.post('/sync/demo/simulate-order');
            setLastSimulation(response.data);
            pushToast({
                tone: 'success',
                title: 'Sample order inserted',
                message: `Added ${response.data?.order_number} (+1 order, +1 item) to PostgreSQL. Click "Sync Changes" next.`,
            });
            await fetchAll(true);
        } catch (error) {
            pushToast({
                tone: 'error',
                title: 'Insert failed',
                message: error?.response?.data?.message ?? 'Failed to insert sample order into source DB.',
            });
        } finally {
            setIsSimulating(false);
        }
    };

    const copyToClipboard = async (text, key) => {
        try {
            await navigator.clipboard.writeText(text);
            setCopiedKey(key);
            window.setTimeout(() => setCopiedKey(''), 1800);
        } catch {
            // Clipboard unavailable in some environments
        }
    };

    const latestRun = activeRun ?? history[0] ?? latestRunsByEntity.all ?? null;
    const hasBlockingRun = Boolean(activeRun && ['queued', 'running', 'rolling_back'].includes(activeRun.status));
    const canRollbackLatest = Boolean(latestRun && ['succeeded', 'partial', 'paused'].includes(latestRun.status));

    const { totalPendingDelta, mismatchEntitiesCount } = useMemo(() => {
        let pending = 0;
        let mismatch = 0;
        entitiesSchema.forEach((entity) => {
            const srcCount = sourceState?.entities?.[entity.key]?.count;
            const tgtCount = targetState?.[entity.key];
            if (typeof srcCount === 'number' && typeof tgtCount === 'number') {
                const diff = srcCount - tgtCount;
                if (diff !== 0) mismatch++;
                if (diff > 0) pending += diff;
            }
        });
        return { totalPendingDelta: pending, mismatchEntitiesCount: mismatch };
    }, [entitiesSchema, sourceState, targetState]);

    const filteredEntities = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        if (!q) return entitiesSchema;
        return entitiesSchema.filter(
            (e) =>
                e.key.toLowerCase().includes(q) ||
                e.label.toLowerCase().includes(q) ||
                e.source_table.toLowerCase().includes(q),
        );
    }, [entitiesSchema, searchQuery]);

    const filteredRecordLogs = useMemo(() => {
        const logs = Array.isArray(runDetails?.record_logs) ? runDetails.record_logs : [];
        if (logStatusFilter === 'all') return logs;
        return logs.filter((log) => log.status === logStatusFilter);
    }, [runDetails, logStatusFilter]);

    const demoEnabled = Boolean(meta?.pipeline?.demo_simulator_enabled);
    const gatewayEnabled = Boolean(meta?.pipeline?.gateway?.enabled);

    return (
        <>
            <Head title={`${appName || 'SyncDeck'} - Control Center`} />

            <AppNavbar
                active="dashboard"
                appName={appName}
                operatorName={operatorName}
                pipeline={meta?.pipeline}
                scheduleMode={meta?.schedule_mode}
                scheduleCron={meta?.schedule_cron}
                pollIntervalSeconds={meta?.poll_interval_seconds}
                onRefresh={() => fetchAll(true)}
                isRefreshing={isRefreshing}
            />

            <main className="mx-auto max-w-7xl space-y-6 px-4 py-6 md:px-6 md:py-8">
                <ToastContainer toasts={toasts} onDismiss={dismissToast} />

                {/* Errors */}
                {(sourceError || targetError) && (
                    <div className="space-y-3">
                        {sourceError && <ErrorAlert label="Source Error" detail={sourceError} />}
                        {targetError && <ErrorAlert label="Target Error" detail={targetError} />}
                    </div>
                )}

                {/* 1. Compact Pipeline Line */}
                {meta?.pipeline && (
                    <section className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white px-5 py-3.5 text-xs">
                        <div className="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <div className="flex items-center gap-2">
                                <span className="font-semibold uppercase tracking-wide text-slate-400">Source</span>
                                <span className="font-mono font-semibold text-slate-900">
                                    {(meta.pipeline.source?.driver || 'db').toUpperCase()} / {meta.pipeline.source?.database || '-'}
                                </span>
                                <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-600">
                                    read-only
                                </span>
                            </div>

                            <span className="text-slate-300">→</span>

                            <div className="flex items-center gap-2">
                                <span className="font-semibold uppercase tracking-wide text-slate-400">Gateway</span>
                                <span className="font-mono font-medium text-slate-700">
                                    {gatewayEnabled ? meta.pipeline.gateway.url : 'Direct connection'}
                                </span>
                            </div>

                            <span className="text-slate-300">→</span>

                            <div className="flex items-center gap-2">
                                <span className="font-semibold uppercase tracking-wide text-slate-400">Target</span>
                                <span className="font-medium text-slate-900">{meta.pipeline.target?.label}</span>
                            </div>
                        </div>

                        {totalPendingDelta > 0 ? (
                            <Badge tone="warning">{totalPendingDelta} pending</Badge>
                        ) : (
                            <Badge tone="success">In sync</Badge>
                        )}
                    </section>
                )}

                {/* 2. Guided 3-Step Workflow */}
                <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div className="grid divide-y divide-slate-200 md:grid-cols-3 md:divide-x md:divide-y-0">
                        {/* Step 1 */}
                        <div className="flex flex-col justify-between p-5">
                            <div>
                                <div className="flex items-center gap-2.5">
                                    <span className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white">
                                        1
                                    </span>
                                    <h2 className="text-sm font-bold text-slate-900">
                                        {demoEnabled ? 'Create test data' : 'Check source'}
                                    </h2>
                                </div>
                                <p className="mt-2 text-xs leading-relaxed text-slate-500">
                                    {demoEnabled
                                        ? 'Optional. Insert one real order and line item into PostgreSQL to test live delta detection.'
                                        : 'Refresh table counts from the read-only source database before running a sync.'}
                                </p>
                            </div>
                            <div className="mt-4">
                                {demoEnabled ? (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="w-full"
                                        onClick={simulateNewOrder}
                                        disabled={isSimulating || hasBlockingRun}
                                    >
                                        {isSimulating ? 'Inserting...' : 'Insert Sample Order'}
                                    </Button>
                                ) : (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="w-full"
                                        onClick={() => fetchAll(true)}
                                        disabled={isRefreshing}
                                    >
                                        Check Source Counts
                                    </Button>
                                )}
                            </div>
                        </div>

                        {/* Step 2 */}
                        <div className="flex flex-col justify-between p-5">
                            <div>
                                <div className="flex items-center gap-2.5">
                                    <span className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-blue-600 text-xs font-bold text-white">
                                        2
                                    </span>
                                    <h2 className="text-sm font-bold text-slate-900">Run sync</h2>
                                </div>
                                <p className="mt-2 text-xs leading-relaxed text-slate-500">
                                    Transfers only new or updated rows in parent-to-child order. Use Force to re-send every row.
                                </p>
                            </div>
                            <div className="mt-4 flex gap-2">
                                <Button
                                    size="sm"
                                    className="flex-1"
                                    onClick={() => startSync('all', false)}
                                    disabled={isStarting || hasBlockingRun}
                                >
                                    {hasBlockingRun
                                        ? 'Syncing...'
                                        : totalPendingDelta > 0
                                          ? `Sync Changes (+${totalPendingDelta})`
                                          : 'Sync New Changes'}
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => startSync('all', true)}
                                    disabled={isStarting || hasBlockingRun}
                                >
                                    Force All
                                </Button>
                            </div>
                        </div>

                        {/* Step 3 */}
                        <div className="flex flex-col justify-between p-5">
                            <div>
                                <div className="flex items-center gap-2.5">
                                    <span className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white">
                                        3
                                    </span>
                                    <h2 className="text-sm font-bold text-slate-900">Verify or rollback</h2>
                                </div>
                                <p className="mt-2 text-xs leading-relaxed text-slate-500">
                                    Inspect source vs target rows side-by-side, or undo the last run. Source DB is never modified.
                                </p>
                            </div>
                            <div className="mt-4 flex gap-2">
                                <Button
                                    variant="dark"
                                    size="sm"
                                    className="flex-1"
                                    onClick={() =>
                                        setExplorerEntity(
                                            entitiesSchema.find((e) => e.key === 'orders')?.key ??
                                                entitiesSchema[0]?.key ??
                                                null,
                                        )
                                    }
                                    disabled={entitiesSchema.length === 0}
                                >
                                    Inspect Data
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="border-red-300 text-red-700 hover:bg-red-50 hover:text-red-800"
                                    disabled={!canRollbackLatest}
                                    onClick={() =>
                                        latestRun &&
                                        runAction(latestRun.id, 'rollback', {
                                            title: `Rollback Run #${latestRun.id}?`,
                                            description:
                                                'Synced target rows from this run will be deleted in reverse dependency order. Your primary Source DB remains untouched.',
                                            confirmLabel: 'Rollback Run',
                                            variant: 'destructive',
                                        })
                                    }
                                >
                                    Rollback
                                </Button>
                                {meta?.target_mode === 'mock' && (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="text-slate-600 hover:bg-slate-100 hover:text-red-700"
                                        onClick={resetTargetDatabase}
                                        disabled={hasBlockingRun}
                                    >
                                        Reset DB
                                    </Button>
                                )}
                            </div>
                        </div>
                    </div>

                    {lastSimulation && (
                        <div className="border-t border-slate-200 bg-slate-50 px-5 py-4">
                            <div className="flex flex-wrap items-center justify-between gap-2 pb-2.5">
                                <p className="text-xs text-slate-700">
                                    Inserted <strong className="font-mono text-slate-900">{lastSimulation.order_number}</strong>{' '}
                                    ({lastSimulation.customer_name} · {lastSimulation.quantity}× {lastSimulation.product_name} = $
                                    {Number(lastSimulation.total_amount).toFixed(2)})
                                </p>
                                <div className="flex items-center gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => copyToClipboard((lastSimulation.executed_sql || []).join('\n'), 'sql')}
                                    >
                                        <Copy className="h-3.5 w-3.5" />
                                        {copiedKey === 'sql' ? 'Copied' : 'Copy SQL'}
                                    </Button>
                                    {lastSimulation.terminal_command && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => copyToClipboard(lastSimulation.terminal_command, 'cli')}
                                        >
                                            <Copy className="h-3.5 w-3.5" />
                                            {copiedKey === 'cli' ? 'Copied' : 'Copy psql'}
                                        </Button>
                                    )}
                                </div>
                            </div>
                            <pre className="overflow-x-auto rounded-lg bg-slate-900 p-3 font-mono text-[11px] leading-relaxed text-emerald-300">
                                {(lastSimulation.executed_sql || []).join('\n')}
                            </pre>
                        </div>
                    )}
                </section>

                {/* 3. Unified Metrics Strip (Zero top borders, zero icons) */}
                <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    {latestRun && (
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-3">
                            <div className="flex flex-wrap items-center gap-2 text-xs">
                                <span className="font-bold text-slate-900">Run #{latestRun.id}</span>
                                <Badge tone={STATUS_TONE[latestRun.status] ?? 'muted'}>
                                    {STATUS_LABEL[latestRun.status] ?? latestRun.status}
                                </Badge>
                                <span className="text-slate-500">
                                    {latestRun.entity} · {formatDateTime(latestRun.started_at)}
                                </span>
                                {latestRun.error_summary && (
                                    <span className="font-medium text-red-600">· {latestRun.error_summary}</span>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {['queued', 'running'].includes(latestRun.status) && (
                                    <Button variant="outline" size="sm" onClick={() => runAction(latestRun.id, 'pause')}>
                                        Pause
                                    </Button>
                                )}
                                {latestRun.status === 'paused' && (
                                    <Button size="sm" onClick={() => runAction(latestRun.id, 'resume')}>
                                        Resume
                                    </Button>
                                )}
                                {['failed', 'partial'].includes(latestRun.status) && (
                                    <Button variant="outline" size="sm" onClick={() => runAction(latestRun.id, 'restart')}>
                                        Restart
                                    </Button>
                                )}
                                <Button variant="ghost" size="sm" onClick={() => fetchRunDetails(latestRun.id, true)}>
                                    View Logs
                                </Button>
                            </div>
                        </div>
                    )}

                    <div className="grid grid-cols-2 divide-y divide-slate-200 sm:grid-cols-3 lg:grid-cols-6 lg:divide-x lg:divide-y-0">
                        <div className="px-5 py-4">
                            <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Read</p>
                            <p className="mt-1 text-2xl font-bold tabular-nums text-slate-900">
                                {Number(latestRun?.source_count ?? 0).toLocaleString()}
                            </p>
                        </div>
                        <div className="px-5 py-4">
                            <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Synced</p>
                            <p className={`mt-1 text-2xl font-bold tabular-nums ${(latestRun?.upserted_count ?? 0) > 0 ? 'text-emerald-700' : 'text-slate-900'}`}>
                                {Number(latestRun?.upserted_count ?? 0).toLocaleString()}
                            </p>
                        </div>
                        <div className="px-5 py-4">
                            <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Deleted</p>
                            <p className="mt-1 text-2xl font-bold tabular-nums text-slate-900">
                                {Number(latestRun?.meta?.deleted_total ?? latestRun?.meta?.rolled_back_records ?? 0).toLocaleString()}
                            </p>
                        </div>
                        <div className="px-5 py-4">
                            <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Skipped (Exists)</p>
                            <p className="mt-1 text-2xl font-bold tabular-nums text-slate-900">
                                {Number(latestRun?.meta?.skipped_existing_count ?? 0).toLocaleString()}
                            </p>
                        </div>
                        <div className="px-5 py-4">
                            <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Skipped (Parent)</p>
                            <p className={`mt-1 text-2xl font-bold tabular-nums ${(latestRun?.meta?.skipped_target_count ?? 0) > 0 ? 'text-amber-700' : 'text-slate-900'}`}>
                                {Number(latestRun?.meta?.skipped_target_count ?? 0).toLocaleString()}
                            </p>
                        </div>
                        <div className="px-5 py-4">
                            <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Failed</p>
                            <p className={`mt-1 text-2xl font-bold tabular-nums ${(latestRun?.failed_count ?? 0) > 0 ? 'text-red-600' : 'text-slate-900'}`}>
                                {Number(latestRun?.failed_count ?? 0).toLocaleString()}
                            </p>
                        </div>
                    </div>
                </section>

                {/* 4. Synced Tables (Clean, Minimal Cards) */}
                <section className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="text-base font-bold text-slate-900">
                                Tables ({entitiesSchema.length})
                            </h2>
                            <p className="text-xs text-slate-500">
                                {mismatchEntitiesCount > 0
                                    ? `${mismatchEntitiesCount} ${mismatchEntitiesCount === 1 ? 'table has' : 'tables have'} unsynced changes.`
                                    : 'All tables are aligned with the target store.'}
                            </p>
                        </div>

                        <div className="relative w-full sm:w-60">
                            <Search className="pointer-events-none absolute left-3 top-2.5 h-3.5 w-3.5 text-slate-400" />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Filter tables..."
                                className="w-full rounded-lg border border-slate-200 bg-white py-2 pl-8 pr-3 text-xs text-slate-900 outline-none focus:border-blue-600 focus:ring-2 focus:ring-blue-600/15"
                            />
                        </div>
                    </div>

                    {filteredEntities.length === 0 ? (
                        <div className="rounded-xl border border-slate-200 bg-white py-10 text-center text-sm text-slate-500">
                            No tables match your filter.
                        </div>
                    ) : (
                        <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                            {filteredEntities.map((entity) => {
                                const srcCount = sourceState?.entities?.[entity.key]?.count ?? null;
                                const tgtCount = targetState?.[entity.key] ?? null;
                                const delta =
                                    typeof srcCount === 'number' && typeof tgtCount === 'number'
                                        ? srcCount - tgtCount
                                        : null;
                                const parentLabels = (entity.depends_on || []).map(
                                    (depKey) => entitiesByKey[depKey]?.label ?? depKey,
                                );

                                return (
                                    <div
                                        key={entity.key}
                                        className="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5"
                                    >
                                        <div>
                                            <div className="flex items-start justify-between gap-2">
                                                <div>
                                                    <h3 className="text-sm font-bold text-slate-900">{entity.label}</h3>
                                                    <p className="mt-0.5 font-mono text-[11px] text-slate-500">
                                                        {entity.source_table} → {entity.target_resource}
                                                    </p>
                                                </div>
                                                <span className="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-600">
                                                    {entity.is_parent ? 'Parent' : 'Child'}
                                                </span>
                                            </div>

                                            <div className="mt-4 grid grid-cols-3 divide-x divide-slate-200 rounded-lg border border-slate-200 bg-slate-50 text-center">
                                                <div className="py-2.5">
                                                    <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                                                        Source
                                                    </p>
                                                    <p className="mt-0.5 text-base font-bold tabular-nums text-slate-900">
                                                        {srcCount ?? '-'}
                                                    </p>
                                                </div>
                                                <div className="py-2.5">
                                                    <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                                                        Target
                                                    </p>
                                                    <p className="mt-0.5 text-base font-bold tabular-nums text-slate-900">
                                                        {tgtCount ?? '-'}
                                                    </p>
                                                </div>
                                                <div className="py-2.5">
                                                    <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                                                        Pending
                                                    </p>
                                                    <p
                                                        className={`mt-0.5 text-base font-bold tabular-nums ${
                                                            delta === null
                                                                ? 'text-slate-400'
                                                                : delta === 0
                                                                  ? 'text-emerald-700'
                                                                  : 'text-amber-700'
                                                        }`}
                                                    >
                                                        {delta === null ? '-' : delta > 0 ? `+${delta}` : delta}
                                                    </p>
                                                </div>
                                            </div>

                                            <p className="mt-3 text-[11px] text-slate-500">
                                                {parentLabels.length === 0
                                                    ? 'Root table (no dependency)'
                                                    : `Depends on: ${parentLabels.join(', ')}`}
                                            </p>
                                        </div>

                                        <div className="mt-4 flex items-center gap-2">
                                            <Button
                                                variant={delta > 0 ? 'default' : 'outline'}
                                                size="sm"
                                                className="flex-1"
                                                disabled={isStarting || hasBlockingRun}
                                                onClick={() => startSync(entity.key, false)}
                                            >
                                                Sync
                                            </Button>
                                            <Button
                                                variant="dark"
                                                size="sm"
                                                className="flex-1"
                                                onClick={() => setExplorerEntity(entity.key)}
                                            >
                                                Inspect
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                disabled={isStarting || hasBlockingRun}
                                                onClick={() => startSync(entity.key, true)}
                                                title={`Force full re-sync for ${entity.label}`}
                                            >
                                                Force
                                            </Button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </section>

                {/* 5. Run History Table */}
                <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div className="border-b border-slate-200 px-5 py-4">
                        <h2 className="text-base font-bold text-slate-900">Run History</h2>
                        <p className="text-xs text-slate-500">Last 10 sync executions.</p>
                    </div>

                    {history.length === 0 ? (
                        <p className="py-10 text-center text-sm text-slate-500">
                            No sync runs yet. Click <strong>Sync New Changes</strong> above to begin.
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b border-slate-200 bg-slate-50 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                                        <th className="px-5 py-3">Run</th>
                                        <th className="px-4 py-3">Scope</th>
                                        <th className="px-4 py-3">Status</th>
                                        <th className="px-4 py-3 text-right">Read</th>
                                        <th className="px-4 py-3 text-right">Synced</th>
                                        <th className="px-4 py-3 text-right">Deleted</th>
                                        <th className="px-4 py-3 text-right">Failed</th>
                                        <th className="px-4 py-3">Started</th>
                                        <th className="px-5 py-3 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200 bg-white">
                                    {history.map((run) => (
                                        <tr key={run.id} className="hover:bg-slate-50">
                                            <td className="px-5 py-3 font-mono text-xs font-semibold text-slate-900">
                                                #{run.id}
                                            </td>
                                            <td className="px-4 py-3 text-xs font-medium text-slate-800">
                                                {run.entity}
                                                {run.force ? (
                                                    <span className="ml-2 rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700">
                                                        FORCE
                                                    </span>
                                                ) : null}
                                            </td>
                                            <td className="px-4 py-3">
                                                <Badge tone={STATUS_TONE[run.status] ?? 'muted'}>
                                                    {STATUS_LABEL[run.status] ?? run.status}
                                                </Badge>
                                            </td>
                                            <td className="px-4 py-3 text-right font-mono text-xs tabular-nums text-slate-700">
                                                {run.source_count ?? 0}
                                            </td>
                                            <td className="px-4 py-3 text-right font-mono text-xs font-semibold tabular-nums text-emerald-700">
                                                {run.upserted_count ?? 0}
                                            </td>
                                            <td className="px-4 py-3 text-right font-mono text-xs tabular-nums text-slate-600">
                                                {run.meta?.deleted_total ?? run.meta?.rolled_back_records ?? 0}
                                            </td>
                                            <td className="px-4 py-3 text-right font-mono text-xs font-semibold tabular-nums text-red-600">
                                                {run.failed_count ?? 0}
                                            </td>
                                            <td className="px-4 py-3 text-xs text-slate-500">
                                                {formatDateTime(run.started_at)}
                                            </td>
                                            <td className="px-5 py-3 text-right">
                                                <div className="inline-flex items-center gap-1.5">
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => fetchRunDetails(run.id, true)}
                                                    >
                                                        Logs
                                                    </Button>
                                                    {['succeeded', 'partial', 'paused'].includes(run.status) && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            className="text-red-700 hover:bg-red-50 hover:text-red-800"
                                                            onClick={() =>
                                                                runAction(run.id, 'rollback', {
                                                                    title: `Rollback Run #${run.id}?`,
                                                                    description:
                                                                        'Synced target rows from this run will be deleted in reverse dependency order. Your primary Source DB remains untouched.',
                                                                    confirmLabel: 'Rollback Run',
                                                                    variant: 'destructive',
                                                                })
                                                            }
                                                        >
                                                            Rollback
                                                        </Button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                {/* 6. Selected Run Logs & Comparison Report */}
                {selectedRunId && (
                    <section
                        ref={logsSectionRef}
                        className="scroll-mt-20 overflow-hidden rounded-xl border border-slate-200 bg-white"
                    >
                        <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                            <div>
                                <h2 className="text-base font-bold text-slate-900">Run #{selectedRunId} Logs</h2>
                                <p className="text-xs text-slate-500">
                                    Per-record outcomes and reconciliation report.
                                </p>
                            </div>
                            <Button
                                variant="ghost"
                                size="icon"
                                onClick={() => setSelectedRunId(null)}
                                aria-label="Close"
                            >
                                <X className="h-4 w-4" />
                            </Button>
                        </div>

                        <div className="p-5">
                            {detailsLoading ? (
                                <p className="py-8 text-center text-sm text-slate-500">Loading logs...</p>
                            ) : runDetails ? (
                                <div className="space-y-4">
                                    {Array.isArray(runDetails.data?.meta?.rollback_order) && (
                                        <div className="rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2 text-xs text-slate-700">
                                            <strong className="text-slate-900">Rollback order:</strong>{' '}
                                            {runDetails.data.meta.rollback_order.join(' → ')}
                                        </div>
                                    )}

                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {['all', 'sent', 'skipped_existing', 'skipped_target', 'failed', 'deleted'].map(
                                            (status) => (
                                                <button
                                                    key={status}
                                                    type="button"
                                                    onClick={() => setLogStatusFilter(status)}
                                                    className={`cursor-pointer rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
                                                        logStatusFilter === status
                                                            ? 'bg-slate-900 text-white'
                                                            : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                                                    }`}
                                                >
                                                    {status}
                                                    {status === 'all'
                                                        ? ` (${runDetails.record_logs_total ?? 0})`
                                                        : ` (${runDetails.record_log_counts?.[status] ?? 0})`}
                                                </button>
                                            ),
                                        )}
                                    </div>

                                    <div className="max-h-96 overflow-auto rounded-lg border border-slate-200">
                                        <table className="w-full text-xs">
                                            <thead className="sticky top-0 border-b border-slate-200 bg-slate-50 text-slate-600">
                                                <tr className="text-left">
                                                    <th className="px-3.5 py-2.5 font-semibold">Table</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">External Key</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">Status</th>
                                                    <th className="px-3.5 py-2.5 font-semibold">Detail</th>
                                                    <th className="px-3.5 py-2.5 text-right font-semibold">Action</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-200 bg-white">
                                                {filteredRecordLogs.length === 0 ? (
                                                    <tr>
                                                        <td colSpan={5} className="px-3.5 py-8 text-center text-slate-500">
                                                            No records match this filter.
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    filteredRecordLogs.slice(0, 200).map((log) => (
                                                        <tr key={log.id} className="hover:bg-slate-50">
                                                            <td className="px-3.5 py-2 font-semibold text-slate-900">
                                                                {log.entity}
                                                            </td>
                                                            <td className="px-3.5 py-2 font-mono text-blue-700">
                                                                {log.external_key ?? '-'}
                                                            </td>
                                                            <td className="px-3.5 py-2">
                                                                <Badge
                                                                    tone={
                                                                        log.status === 'sent'
                                                                            ? 'success'
                                                                            : log.status === 'failed'
                                                                              ? 'danger'
                                                                              : 'warning'
                                                                    }
                                                                >
                                                                    {log.status}
                                                                </Badge>
                                                            </td>
                                                            <td className="px-3.5 py-2 text-slate-600">
                                                                {log.reason ?? '-'}
                                                            </td>
                                                            <td className="px-3.5 py-2 text-right">
                                                                {log.status === 'sent' && log.external_key ? (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            rollbackSingleRecord(
                                                                                selectedRunId,
                                                                                log.entity,
                                                                                log.external_key,
                                                                            )
                                                                        }
                                                                        className="cursor-pointer rounded px-2 py-1 text-[11px] font-semibold text-red-700 hover:bg-red-50"
                                                                    >
                                                                        Remove
                                                                    </button>
                                                                ) : (
                                                                    <span className="text-slate-300">-</span>
                                                                )}
                                                            </td>
                                                        </tr>
                                                    ))
                                                )}
                                            </tbody>
                                        </table>
                                    </div>

                                    <ComparisonReport syncRunId={selectedRunId} />
                                </div>
                            ) : (
                                <p className="text-sm text-red-600">Unable to load details for this run.</p>
                            )}
                        </div>
                    </section>
                )}

                {explorerEntity && (
                    <DataExplorerModal
                        entity={explorerEntity}
                        onClose={() => setExplorerEntity(null)}
                    />
                )}

                <ConfirmDialog
                    open={Boolean(confirmState)}
                    title={confirmState?.title}
                    description={confirmState?.description}
                    confirmLabel={confirmState?.confirmLabel}
                    variant={confirmState?.variant}
                    loading={confirmLoading}
                    onConfirm={confirmState?.onConfirm}
                    onCancel={() => {
                        if (!confirmLoading) setConfirmState(null);
                    }}
                />
            </main>
        </>
    );
}
