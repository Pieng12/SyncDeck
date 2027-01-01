import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { RefreshCw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

export default function ComparisonReport({ syncRunId }) {
  const [comparisons, setComparisons] = useState(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [activeTab, setActiveTab] = useState('missing_in_target');
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(true);

  const fetchComparisons = async (isRefresh = false, pageNumber = 1) => {
    if (!syncRunId) return;

    if (isRefresh) {
      setRefreshing(true);
    } else {
      setLoading(true);
    }

    try {
      const response = await axios.get(`/sync/runs/${syncRunId}/comparisons`, {
        params: { page: pageNumber },
      });
      setComparisons(response.data);
      setHasMore(Boolean(response.data?.pagination?.has_more));
      setPage(pageNumber);
    } catch (error) {
      console.error('Failed to fetch comparison report:', error);
      if (!isRefresh) {
        setComparisons(null);
      }
    } finally {
      if (isRefresh) {
        setRefreshing(false);
      } else {
        setLoading(false);
      }
    }
  };

  useEffect(() => {
    if (!syncRunId) return;
    fetchComparisons(false, 1);
  }, [syncRunId]);

  if (loading) {
    return <div className="py-4 text-xs text-slate-500">Loading reconciliation report...</div>;
  }

  if (!comparisons) {
    return <div className="py-4 text-xs text-red-600">Failed to load reconciliation report.</div>;
  }

  const { summary, by_type } = comparisons;

  return (
    <div className="mt-6 border-t border-slate-200 pt-6">
      <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
        <div>
          <h3 className="text-sm font-bold text-slate-900">Reconciliation Report</h3>
          <p className="text-xs text-slate-500">Discrepancies detected between Source DB and Target Store.</p>
        </div>
        <Button variant="outline" size="sm" onClick={() => fetchComparisons(true, 1)} disabled={refreshing}>
          <RefreshCw className={refreshing ? 'h-3.5 w-3.5 animate-spin' : 'h-3.5 w-3.5'} />
          {refreshing ? 'Checking...' : 'Refresh'}
        </Button>
      </div>

      <div className="mb-5 grid grid-cols-2 overflow-hidden rounded-lg border border-slate-200 bg-white md:grid-cols-4 divide-y md:divide-y-0 md:divide-x divide-slate-200">
        <div className="p-3.5">
          <div className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Total</div>
          <div className="mt-1 text-xl font-bold text-slate-900 tabular-nums">{summary.total}</div>
        </div>
        <div className="p-3.5">
          <div className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Detected</div>
          <div className={`mt-1 text-xl font-bold tabular-nums ${summary.detected > 0 ? 'text-amber-700' : 'text-slate-900'}`}>
            {summary.detected}
          </div>
        </div>
        <div className="p-3.5">
          <div className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Resolved</div>
          <div className={`mt-1 text-xl font-bold tabular-nums ${summary.resolved > 0 ? 'text-emerald-700' : 'text-slate-900'}`}>
            {summary.resolved}
          </div>
        </div>
        <div className="p-3.5">
          <div className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Ignored</div>
          <div className="mt-1 text-xl font-bold text-slate-900 tabular-nums">{summary.ignored}</div>
        </div>
      </div>

      <div className="mb-4 flex gap-1.5 overflow-x-auto border-b border-slate-200 pb-2">
        {[
          { key: 'missing_in_target', label: 'Missing in Target' },
          { key: 'missing_in_source', label: 'Missing in Source' },
          { key: 'timestamp_conflict', label: 'Timestamp Conflicts' },
        ].map((tab) => (
          <button
            key={tab.key}
            type="button"
            onClick={() => setActiveTab(tab.key)}
            className={`cursor-pointer whitespace-nowrap rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
              activeTab === tab.key
                ? 'bg-slate-900 text-white'
                : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
            }`}
          >
            {tab.label} ({by_type[tab.key]?.length || 0})
          </button>
        ))}
      </div>

      <div>
        {activeTab === 'missing_in_target' && (
          <RecordList records={by_type.missing_in_target} emptyText="No records missing in target." />
        )}
        {activeTab === 'missing_in_source' && (
          <RecordList records={by_type.missing_in_source} emptyText="No orphaned records missing in source." />
        )}
        {activeTab === 'timestamp_conflict' && (
          <RecordList records={by_type.timestamp_conflict} emptyText="No timestamp conflicts recorded." />
        )}
      </div>

      {comparisons?.pagination && (
        <div className="mt-4 flex items-center justify-end gap-2">
          <Button
            variant="outline"
            size="sm"
            onClick={() => fetchComparisons(true, Math.max(1, page - 1))}
            disabled={refreshing || page <= 1}
          >
            Previous
          </Button>
          <span className="text-xs font-medium text-slate-500">Page {page}</span>
          <Button
            variant="outline"
            size="sm"
            onClick={() => fetchComparisons(true, page + 1)}
            disabled={refreshing || !hasMore}
          >
            Next
          </Button>
        </div>
      )}
    </div>
  );
}

function RecordList({ records, emptyText }) {
  if (!records || records.length === 0) {
    return (
      <div className="rounded-lg border border-dashed border-slate-300 bg-slate-50 py-6 text-center text-xs text-slate-500">
        {emptyText}
      </div>
    );
  }

  return (
    <div className="overflow-x-auto rounded-lg border border-slate-200">
      <table className="w-full text-xs">
        <thead className="border-b border-slate-200 bg-slate-50 text-slate-600">
          <tr>
            <th className="px-4 py-2.5 text-left font-semibold">External Key</th>
            <th className="px-4 py-2.5 text-left font-semibold">Status</th>
            <th className="px-4 py-2.5 text-left font-semibold">Resolution</th>
            <th className="px-4 py-2.5 text-left font-semibold">Recorded At</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-200 bg-white">
          {records.map((record, idx) => (
            <tr key={idx} className="hover:bg-slate-50">
              <td className="px-4 py-2.5 font-mono font-semibold text-slate-900">{record.external_key}</td>
              <td className="px-4 py-2.5">
                <Badge
                  tone={
                    record.status === 'resolved'
                      ? 'success'
                      : record.status === 'detected'
                        ? 'warning'
                        : 'muted'
                  }
                >
                  {record.status}
                </Badge>
              </td>
              <td className="px-4 py-2.5 font-mono text-slate-600">
                {record.resolution ? JSON.stringify(record.resolution) : '-'}
              </td>
              <td className="px-4 py-2.5 text-slate-500">
                {record.created_at ? new Date(record.created_at).toLocaleString() : '-'}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
