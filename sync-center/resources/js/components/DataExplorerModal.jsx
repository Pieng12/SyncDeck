import { useEffect, useState } from 'react';
import axios from 'axios';
import { ChevronDown, ChevronRight, RefreshCw, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

function previewFields(obj) {
    if (!obj || typeof obj !== 'object') return [];
    const ignored = new Set(['created_at', 'updated_at', '_parent_keys']);
    return Object.entries(obj)
        .filter(([k]) => !ignored.has(k))
        .slice(0, 4);
}

export default function DataExplorerModal({ entity, onClose }) {
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [expandedSource, setExpandedSource] = useState({});
    const [expandedTarget, setExpandedTarget] = useState({});

    const load = async () => {
        if (!entity) return;
        setLoading(true);
        setError('');
        try {
            const res = await axios.get(`/sync/explorer/${entity}`, { params: { limit: 25 } });
            setData(res.data);
        } catch (err) {
            setError(err?.response?.data?.message ?? 'Failed to inspect entity data.');
            setData(null);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        load();
    }, [entity]);

    if (!entity) return null;

    const toggleSource = (idx) => {
        setExpandedSource((prev) => ({ ...prev, [idx]: !prev[idx] }));
    };

    const toggleTarget = (idx) => {
        setExpandedTarget((prev) => ({ ...prev, [idx]: !prev[idx] }));
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/70 p-4">
            <div className="flex max-h-[88vh] w-full max-w-6xl flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl">
                {/* Clean White Header */}
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-white px-6 py-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2.5">
                            <h2 className="text-base font-bold text-slate-900">
                                {data?.label ?? entity}
                            </h2>
                            <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-medium text-slate-600">
                                {data?.source_table ?? entity} → {data?.target_resource ?? entity}
                            </span>
                        </div>
                        <p className="mt-0.5 text-xs text-slate-500">
                            Raw rows from Source DB compared side-by-side with mapped payloads in Target Store. Click a row to inspect JSON.
                        </p>
                    </div>

                    <div className="flex items-center gap-2">
                        {data?.summary && (
                            <div className="flex items-center gap-1.5 pr-1 text-xs font-medium text-slate-600">
                                <span className="text-emerald-700">{data.summary.synced_in_sample} synced</span>
                                <span className="text-slate-300">·</span>
                                <span className={data.summary.pending_in_sample > 0 ? 'text-amber-700' : 'text-slate-500'}>
                                    {data.summary.pending_in_sample} pending
                                </span>
                            </div>
                        )}
                        <Button variant="outline" size="sm" onClick={load} disabled={loading}>
                            <RefreshCw className={loading ? 'h-3.5 w-3.5 animate-spin' : 'h-3.5 w-3.5'} />
                            Refresh
                        </Button>
                        <Button variant="ghost" size="icon" onClick={onClose} aria-label="Close">
                            <X className="h-4 w-4" />
                        </Button>
                    </div>
                </div>

                {/* Body */}
                <div className="flex-1 overflow-y-auto bg-slate-50 p-6">
                    {loading ? (
                        <div className="rounded-lg border border-slate-200 bg-white py-14 text-center text-sm text-slate-500">
                            Loading rows from source and target...
                        </div>
                    ) : error ? (
                        <div className="rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800">
                            {error}
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                            {/* Source Pane */}
                            <div className="space-y-2.5">
                                <div className="flex items-center justify-between px-0.5">
                                    <h3 className="text-xs font-bold uppercase tracking-wide text-slate-700">
                                        Source DB ({data?.source_rows?.length ?? 0})
                                    </h3>
                                    <span className="font-mono text-[11px] text-slate-500">
                                        {data?.source_table}
                                    </span>
                                </div>

                                {!data?.source_rows?.length ? (
                                    <div className="rounded-lg border border-dashed border-slate-300 bg-white p-8 text-center text-xs text-slate-500">
                                        No rows found in source database.
                                    </div>
                                ) : (
                                    <div className="overflow-hidden rounded-lg border border-slate-200 bg-white divide-y divide-slate-200">
                                        {data.source_rows.map((row, idx) => {
                                            const isOpen = Boolean(expandedSource[idx]);
                                            const isSynced = row.sync_status === 'synced';
                                            return (
                                                <div key={`src-${idx}`}>
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleSource(idx)}
                                                        className="flex w-full cursor-pointer items-center justify-between gap-2 px-3.5 py-2.5 text-left hover:bg-slate-50"
                                                    >
                                                        <div className="flex min-w-0 items-center gap-2">
                                                            {isOpen ? (
                                                                <ChevronDown className="h-3.5 w-3.5 shrink-0 text-slate-400" />
                                                            ) : (
                                                                <ChevronRight className="h-3.5 w-3.5 shrink-0 text-slate-400" />
                                                            )}
                                                            <div className="min-w-0">
                                                                <div className="flex items-center gap-2">
                                                                    <span className="font-mono text-xs font-semibold text-slate-900">
                                                                        #{row.primary_key}
                                                                    </span>
                                                                    <span className="font-mono text-[11px] text-slate-500">
                                                                        → {row.expected_external_key}
                                                                    </span>
                                                                </div>
                                                                <p className="mt-0.5 truncate text-[11px] text-slate-500">
                                                                    {previewFields(row.raw)
                                                                        .map(([k, v]) => `${k}: ${String(v ?? '-')}`)
                                                                        .join(' · ')}
                                                                </p>
                                                            </div>
                                                        </div>
                                                        <Badge tone={isSynced ? 'success' : 'warning'} className="shrink-0">
                                                            {isSynced ? 'Synced' : 'Pending'}
                                                        </Badge>
                                                    </button>
                                                    {isOpen && (
                                                        <pre className="max-h-56 overflow-auto border-t border-slate-200 bg-slate-900 p-3 font-mono text-[11px] text-slate-100">
                                                            {JSON.stringify(row.raw, null, 2)}
                                                        </pre>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>

                            {/* Target Pane */}
                            <div className="space-y-2.5">
                                <div className="flex items-center justify-between px-0.5">
                                    <h3 className="text-xs font-bold uppercase tracking-wide text-slate-700">
                                        Target Store ({data?.target_rows?.length ?? 0})
                                    </h3>
                                    <span className="font-mono text-[11px] text-slate-500">
                                        {data?.target_resource}
                                    </span>
                                </div>

                                {!data?.target_rows?.length ? (
                                    <div className="rounded-lg border border-dashed border-slate-300 bg-white p-8 text-center text-xs text-slate-500">
                                        No records in target yet. Run Sync New Changes to transfer rows.
                                    </div>
                                ) : (
                                    <div className="overflow-hidden rounded-lg border border-slate-200 bg-white divide-y divide-slate-200">
                                        {data.target_rows.map((row, idx) => {
                                            const isOpen = Boolean(expandedTarget[idx]);
                                            const innerPayload = row.payload?.payload ?? row.payload ?? {};
                                            const parentKeys = innerPayload?._parent_keys ?? null;
                                            return (
                                                <div key={`tgt-${idx}`}>
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleTarget(idx)}
                                                        className="flex w-full cursor-pointer items-center justify-between gap-2 px-3.5 py-2.5 text-left hover:bg-slate-50"
                                                    >
                                                        <div className="flex min-w-0 items-center gap-2">
                                                            {isOpen ? (
                                                                <ChevronDown className="h-3.5 w-3.5 shrink-0 text-slate-400" />
                                                            ) : (
                                                                <ChevronRight className="h-3.5 w-3.5 shrink-0 text-slate-400" />
                                                            )}
                                                            <div className="min-w-0">
                                                                <div className="flex flex-wrap items-center gap-1.5">
                                                                    <span className="font-mono text-xs font-semibold text-slate-900">
                                                                        {row.external_key}
                                                                    </span>
                                                                    {parentKeys &&
                                                                        Object.entries(parentKeys).map(([pEntity, pKey]) => (
                                                                            <span
                                                                                key={pEntity}
                                                                                className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] font-medium text-slate-600"
                                                                            >
                                                                                {pEntity}: {pKey}
                                                                            </span>
                                                                        ))}
                                                                </div>
                                                                <p className="mt-0.5 truncate text-[11px] text-slate-500">
                                                                    {previewFields(innerPayload)
                                                                        .map(([k, v]) => `${k}: ${String(v ?? '-')}`)
                                                                        .join(' · ')}
                                                                </p>
                                                            </div>
                                                        </div>
                                                        <span className="shrink-0 font-mono text-[11px] text-slate-400">
                                                            {row.received_at
                                                                ? new Date(row.received_at).toLocaleTimeString()
                                                                : '-'}
                                                        </span>
                                                    </button>
                                                    {isOpen && (
                                                        <pre className="max-h-56 overflow-auto border-t border-slate-200 bg-slate-900 p-3 font-mono text-[11px] text-emerald-300">
                                                            {JSON.stringify(row.payload ?? row, null, 2)}
                                                        </pre>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
