import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Head, usePage } from '@inertiajs/react';
import { RefreshCw, Search, X } from 'lucide-react';
import AppNavbar from '@/components/AppNavbar';
import ToastContainer from '@/components/ToastContainer';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

function formatCellValue(value) {
    if (value === null || value === undefined) {
        return <span className="font-mono italic text-slate-400">NULL</span>;
    }
    if (typeof value === 'boolean') {
        return <span className="font-mono text-xs">{value ? 'true' : 'false'}</span>;
    }
    const text = typeof value === 'object' ? JSON.stringify(value) : String(value);
    if (text.length > 64) {
        return (
            <span title={text} className="font-mono text-xs">
                {text.slice(0, 64)}…
            </span>
        );
    }
    return <span className="font-mono text-xs">{text}</span>;
}

export default function DatabaseBrowser() {
    const { auth, appName, syncOperatorKey } = usePage().props;
    const operatorName = auth?.syncUser?.name ?? 'Operator';

    const [meta, setMeta] = useState(null);
    const [tables, setTables] = useState([]);
    const [selectedEntity, setSelectedEntity] = useState('');
    const [selectedDb, setSelectedDb] = useState('source'); // 'source' | 'target'
    const [statusFilter, setStatusFilter] = useState('all'); // 'all' | 'synced' | 'pending'
    const [searchInput, setSearchInput] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [page, setPage] = useState(1);

    const [gridData, setGridData] = useState(null);
    const [isTablesLoading, setIsTablesLoading] = useState(true);
    const [isRowsLoading, setIsRowsLoading] = useState(false);
    const [isSyncing, setIsSyncing] = useState(false);
    const [expandedRow, setExpandedRow] = useState(null);
    const [toasts, setToasts] = useState([]);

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

    const loadTables = useCallback(async () => {
        setIsTablesLoading(true);
        try {
            const [metaRes, tablesRes] = await Promise.all([
                axios.get('/sync/meta-summary'),
                axios.get('/sync/database/tables'),
            ]);
            setMeta(metaRes.data ?? null);
            const list = Array.isArray(tablesRes.data?.tables) ? tablesRes.data.tables : [];
            setTables(list);
            setSelectedEntity((prev) => (prev && list.some((t) => t.key === prev) ? prev : list[0]?.key ?? ''));
        } catch (error) {
            pushToast({
                tone: 'error',
                title: 'Failed to load tables',
                message: error?.response?.data?.message ?? 'Unable to fetch database table list.',
            });
        } finally {
            setIsTablesLoading(false);
        }
    }, [pushToast]);

    const loadRows = useCallback(
        async (entity, db, status, q, pageNum) => {
            if (!entity) return;
            setIsRowsLoading(true);
            setExpandedRow(null);
            try {
                const res = await axios.get(`/sync/database/rows/${entity}`, {
                    params: {
                        db,
                        status: db === 'source' ? status : 'all',
                        q,
                        page: pageNum,
                        per_page: 25,
                    },
                });
                setGridData(res.data);
            } catch (error) {
                pushToast({
                    tone: 'error',
                    title: 'Failed to load rows',
                    message: error?.response?.data?.message ?? `Unable to read rows from ${entity}.`,
                });
                setGridData(null);
            } finally {
                setIsRowsLoading(false);
            }
        },
        [pushToast],
    );

    useEffect(() => {
        loadTables();
    }, [loadTables]);

    useEffect(() => {
        if (!selectedEntity) return;
        loadRows(selectedEntity, selectedDb, statusFilter, searchQuery, page);
    }, [selectedEntity, selectedDb, statusFilter, searchQuery, page, loadRows]);

    const handleRefresh = async () => {
        await loadTables();
        if (selectedEntity) {
            await loadRows(selectedEntity, selectedDb, statusFilter, searchQuery, page);
        }
    };

    const handleSelectTable = (entityKey) => {
        setSelectedEntity(entityKey);
        setPage(1);
    };

    const handleSwitchDb = (db) => {
        setSelectedDb(db);
        setStatusFilter('all');
        setPage(1);
    };

    const handleSearchSubmit = (event) => {
        event.preventDefault();
        setSearchQuery(searchInput.trim());
        setPage(1);
    };

    const clearSearch = () => {
        setSearchInput('');
        setSearchQuery('');
        setPage(1);
    };

    const syncCurrentTable = async () => {
        if (!selectedEntity) return;
        setIsSyncing(true);
        try {
            const headers = syncOperatorKey ? { 'X-Sync-Operator-Key': syncOperatorKey } : {};
            const res = await axios.post(
                '/sync/runs',
                { entity: selectedEntity, force: false, triggered_by: operatorName },
                { headers },
            );
            pushToast({
                tone: 'success',
                title: `Syncing ${selectedEntity}`,
                message: res.data?.message ?? 'Delta sync started in the background.',
            });
            window.setTimeout(() => {
                handleRefresh();
            }, 1500);
        } catch (error) {
            pushToast({
                tone: 'error',
                title: 'Sync failed',
                message: error?.response?.data?.message ?? 'Unable to start sync.',
            });
        } finally {
            setIsSyncing(false);
        }
    };

    const activeTableMeta = tables.find((t) => t.key === selectedEntity) ?? null;
    const pagination = gridData?.pagination ?? { page: 1, per_page: 25, total: 0, last_page: 1 };
    const startIdx = pagination.total === 0 ? 0 : (pagination.page - 1) * pagination.per_page + 1;
    const endIdx = Math.min(pagination.total, pagination.page * pagination.per_page);

    return (
        <>
            <Head title={`Database Browser - ${appName || 'SyncDeck'}`} />

            <AppNavbar
                active="database"
                appName={appName}
                operatorName={operatorName}
                pipeline={meta?.pipeline}
                scheduleMode={meta?.schedule_mode}
                scheduleCron={meta?.schedule_cron}
                pollIntervalSeconds={meta?.poll_interval_seconds}
                onRefresh={handleRefresh}
                isRefreshing={isTablesLoading || isRowsLoading}
            />

            <main className="mx-auto max-w-7xl px-4 py-6 md:px-6">
                <ToastContainer toasts={toasts} onDismiss={dismissToast} />

                <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-lg font-bold text-slate-900">Database Browser</h1>
                        <p className="text-xs text-slate-500">
                            Browse every table in your primary read-only Source DB and Target Store side-by-side.
                        </p>
                    </div>

                    {/* Database Switcher */}
                    <div className="inline-flex rounded-lg border border-slate-300 bg-white p-1">
                        <button
                            type="button"
                            onClick={() => handleSwitchDb('source')}
                            className={`cursor-pointer rounded-md px-3.5 py-1.5 text-xs font-semibold transition-colors ${
                                selectedDb === 'source'
                                    ? 'bg-slate-900 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                            }`}
                        >
                            Primary Source DB
                        </button>
                        <button
                            type="button"
                            onClick={() => handleSwitchDb('target')}
                            className={`cursor-pointer rounded-md px-3.5 py-1.5 text-xs font-semibold transition-colors ${
                                selectedDb === 'target'
                                    ? 'bg-slate-900 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                            }`}
                        >
                            Target Store
                        </button>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-5 lg:grid-cols-[240px_1fr]">
                    {/* Left Sidebar: Tables List */}
                    <aside className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="mb-2 flex items-center justify-between px-2 py-1">
                            <span className="text-[11px] font-bold uppercase tracking-wide text-slate-500">
                                {selectedDb === 'source' ? 'Source Tables' : 'Target Tables'} ({tables.length})
                            </span>
                        </div>

                        {isTablesLoading && tables.length === 0 ? (
                            <p className="px-2 py-4 text-xs text-slate-500">Loading tables...</p>
                        ) : (
                            <ul className="space-y-1">
                                {tables.map((tbl) => {
                                    const isActive = tbl.key === selectedEntity;
                                    const rowCount = selectedDb === 'source' ? tbl.source_count : tbl.target_count;
                                    return (
                                        <li key={tbl.key}>
                                            <button
                                                type="button"
                                                onClick={() => handleSelectTable(tbl.key)}
                                                className={`flex w-full cursor-pointer items-center justify-between rounded-lg px-3 py-2 text-left text-xs transition-colors ${
                                                    isActive
                                                        ? 'bg-slate-900 font-semibold text-white'
                                                        : 'text-slate-700 hover:bg-slate-100'
                                                }`}
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate font-mono">
                                                        {selectedDb === 'source' ? tbl.source_table : tbl.target_resource}
                                                    </p>
                                                    {selectedDb === 'source' && tbl.pending_count > 0 && (
                                                        <p
                                                            className={`mt-0.5 text-[10px] font-semibold ${
                                                                isActive ? 'text-amber-300' : 'text-amber-700'
                                                            }`}
                                                        >
                                                            +{tbl.pending_count} pending
                                                        </p>
                                                    )}
                                                </div>
                                                <span
                                                    className={`ml-2 shrink-0 rounded px-1.5 py-0.5 font-mono text-[11px] tabular-nums ${
                                                        isActive
                                                            ? 'bg-slate-800 text-slate-100'
                                                            : 'bg-slate-100 text-slate-600'
                                                    }`}
                                                >
                                                    {rowCount ?? '-'}
                                                </span>
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}

                        {meta?.pipeline && (
                            <div className="mt-4 border-t border-slate-200 px-2 pt-3 text-[11px] text-slate-500">
                                <p className="font-semibold text-slate-700">
                                    {selectedDb === 'source' ? 'Connected source' : 'Connected target'}
                                </p>
                                <p className="mt-0.5 break-all font-mono text-[10px]">
                                    {selectedDb === 'source'
                                        ? `${(meta.pipeline.source?.driver || 'db').toUpperCase()} · ${meta.pipeline.source?.database || '-'}`
                                        : meta.pipeline.target?.label}
                                </p>
                            </div>
                        )}
                    </aside>

                    {/* Right Area: SQL Data Grid */}
                    <section className="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white">
                        {/* Grid Toolbar */}
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-3.5">
                            <div className="flex flex-wrap items-center gap-3">
                                <div>
                                    <h2 className="font-mono text-sm font-bold text-slate-900">
                                        {gridData?.table_name ?? selectedEntity ?? '-'}
                                    </h2>
                                    <p className="text-[11px] text-slate-500">
                                        {selectedDb === 'source'
                                            ? 'Primary Source DB (read-only)'
                                            : 'Target Store (mapped relational view)'}
                                    </p>
                                </div>

                                {selectedDb === 'source' && gridData?.counts && (
                                    <div className="flex items-center gap-1 border-l border-slate-200 pl-3">
                                        {[
                                            { key: 'all', label: `All (${gridData.counts.total_all ?? 0})` },
                                            { key: 'synced', label: `Synced (${gridData.counts.synced ?? 0})` },
                                            { key: 'pending', label: `Pending (${gridData.counts.pending ?? 0})` },
                                        ].map((item) => (
                                            <button
                                                key={item.key}
                                                type="button"
                                                onClick={() => {
                                                    setStatusFilter(item.key);
                                                    setPage(1);
                                                }}
                                                className={`cursor-pointer rounded-md px-2.5 py-1 text-xs font-semibold transition-colors ${
                                                    statusFilter === item.key
                                                        ? 'bg-slate-900 text-white'
                                                        : 'text-slate-600 hover:bg-slate-100'
                                                }`}
                                            >
                                                {item.label}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                <form onSubmit={handleSearchSubmit} className="relative">
                                    <Search className="pointer-events-none absolute left-2.5 top-2.5 h-3.5 w-3.5 text-slate-400" />
                                    <input
                                        type="text"
                                        value={searchInput}
                                        onChange={(e) => setSearchInput(e.target.value)}
                                        placeholder="Search rows..."
                                        className="w-44 rounded-lg border border-slate-200 bg-white py-1.5 pl-8 pr-7 text-xs text-slate-900 outline-none focus:border-blue-600 focus:ring-2 focus:ring-blue-600/15"
                                    />
                                    {searchInput && (
                                        <button
                                            type="button"
                                            onClick={clearSearch}
                                            className="absolute right-2 top-2 cursor-pointer text-slate-400 hover:text-slate-700"
                                            aria-label="Clear search"
                                        >
                                            <X className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </form>

                                {selectedDb === 'source' && activeTableMeta?.pending_count > 0 && (
                                    <Button
                                        size="sm"
                                        onClick={syncCurrentTable}
                                        disabled={isSyncing}
                                    >
                                        {isSyncing ? 'Syncing...' : `Sync +${activeTableMeta.pending_count}`}
                                    </Button>
                                )}

                                <Button
                                    variant="outline"
                                    size="icon"
                                    onClick={() => loadRows(selectedEntity, selectedDb, statusFilter, searchQuery, page)}
                                    disabled={isRowsLoading}
                                    title="Reload table"
                                    aria-label="Reload table"
                                >
                                    <RefreshCw className={isRowsLoading ? 'h-3.5 w-3.5 animate-spin' : 'h-3.5 w-3.5'} />
                                </Button>
                            </div>
                        </div>

                        {/* Data Table */}
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50 text-slate-600">
                                    <tr>
                                        {selectedDb === 'source' && (
                                            <th className="whitespace-nowrap px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wide">
                                                Sync
                                            </th>
                                        )}
                                        {(gridData?.columns ?? []).map((col) => (
                                            <th
                                                key={col}
                                                className="whitespace-nowrap px-4 py-2.5 font-mono text-[11px] font-semibold text-slate-700"
                                            >
                                                {col}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200 bg-white">
                                    {isRowsLoading ? (
                                        <tr>
                                            <td
                                                colSpan={(gridData?.columns?.length ?? 1) + 1}
                                                className="px-4 py-12 text-center text-xs text-slate-500"
                                            >
                                                Loading rows...
                                            </td>
                                        </tr>
                                    ) : !gridData?.rows?.length ? (
                                        <tr>
                                            <td
                                                colSpan={(gridData?.columns?.length ?? 1) + 1}
                                                className="px-4 py-12 text-center text-xs text-slate-500"
                                            >
                                                {selectedDb === 'target'
                                                    ? 'This target table is empty. Run a sync from the Dashboard to populate it.'
                                                    : 'No rows match the current filter.'}
                                            </td>
                                        </tr>
                                    ) : (
                                        gridData.rows.map((row, idx) => {
                                            const isExpanded = expandedRow === idx;
                                            return (
                                                <tr
                                                    key={idx}
                                                    onClick={() => setExpandedRow(isExpanded ? null : idx)}
                                                    className={`cursor-pointer transition-colors ${
                                                        isExpanded ? 'bg-blue-50' : 'hover:bg-slate-50'
                                                    }`}
                                                >
                                                    {selectedDb === 'source' && (
                                                        <td className="whitespace-nowrap px-4 py-2.5">
                                                            <Badge tone={row._sync_status === 'synced' ? 'success' : 'warning'}>
                                                                {row._sync_status === 'synced' ? 'Synced' : 'Pending'}
                                                            </Badge>
                                                        </td>
                                                    )}
                                                    {(gridData?.columns ?? []).map((col) => (
                                                        <td
                                                            key={col}
                                                            className="whitespace-nowrap px-4 py-2.5 text-slate-800"
                                                        >
                                                            {formatCellValue(row[col])}
                                                        </td>
                                                    ))}
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {/* Optional Row JSON Inspector */}
                        {expandedRow !== null && gridData?.rows?.[expandedRow] && (
                            <div className="border-t border-slate-200 bg-slate-900 p-4">
                                <div className="mb-2 flex items-center justify-between">
                                    <span className="font-mono text-[11px] font-semibold text-slate-300">
                                        Row JSON Inspector
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setExpandedRow(null)}
                                        className="cursor-pointer rounded px-2 py-0.5 text-[11px] font-medium text-slate-300 hover:bg-slate-800 hover:text-white"
                                    >
                                        Close
                                    </button>
                                </div>
                                <pre className="max-h-60 overflow-auto font-mono text-[11px] leading-relaxed text-emerald-300">
                                    {JSON.stringify(
                                        gridData.rows[expandedRow]._raw_envelope ?? gridData.rows[expandedRow],
                                        null,
                                        2,
                                    )}
                                </pre>
                            </div>
                        )}

                        {/* Pagination Footer */}
                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50 px-5 py-3 text-xs text-slate-600">
                            <span>
                                Showing <strong className="tabular-nums text-slate-900">{startIdx}–{endIdx}</strong> of{' '}
                                <strong className="tabular-nums text-slate-900">{pagination.total}</strong> rows
                                <span className="ml-2 text-slate-400">· Click any row to inspect full JSON</span>
                            </span>

                            <div className="flex items-center gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={pagination.page <= 1 || isRowsLoading}
                                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                                >
                                    Previous
                                </Button>
                                <span className="font-mono text-[11px] text-slate-600">
                                    {pagination.page} / {pagination.last_page}
                                </span>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={pagination.page >= pagination.last_page || isRowsLoading}
                                    onClick={() => setPage((p) => Math.min(pagination.last_page, p + 1))}
                                >
                                    Next
                                </Button>
                            </div>
                        </div>
                    </section>
                </div>
            </main>
        </>
    );
}
