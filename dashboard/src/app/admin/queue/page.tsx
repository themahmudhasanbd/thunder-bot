"use client";

import { useCallback, useEffect, useState } from "react";
import { Inbox, RotateCcw } from "lucide-react";
import {api, friendlyError} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { failedJobExcerpt, unwrapKey, type FailedJob } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { StatCard } from "@/components/ui/StatCard";
import { DataTable } from "@/components/ui/DataTable";
import { Button } from "@/components/ui/Button";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";

export default function AdminQueuePage() {
  const [pending, setPending] = useState<number>(0);
  const [failed, setFailed] = useState<FailedJob[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [retrying, setRetrying] = useState<number | string | null>(null);
  const [rowError, setRowError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/admin/queue");
      const o = (res ?? {}) as Record<string, unknown>;
      const p = Number(o.pending);
      setPending(Number.isFinite(p) ? p : 0);
      setFailed(unwrapKey<FailedJob>(o.failed, ["failed"]));
    } catch (e) {
      setError(friendlyError(e));
      setFailed([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const retry = async (job: FailedJob) => {
    setRetrying(job.id);
    setRowError(null);
    try {
      await api(`/api/admin/queue/retry/${job.id}`, { method: "POST" });
      await load();
    } catch (e) {
      setRowError(friendlyError(e));
    } finally {
      setRetrying(null);
    }
  };

  if (loading) return <LoadingPanel label="Loading queue…" />;

  return (
    <>
      <PageHeader
        title="Queue"
        description="Background jobs: AI replies, webhooks, and notifications waiting to run."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}
      {rowError && (
        <p className="mb-6 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {rowError}
        </p>
      )}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Pending jobs" value={String(pending)} icon={Inbox} hint="waiting to run" />
        <StatCard
          label="Failed jobs"
          value={String(failed.length)}
          icon={RotateCcw}
          hint={failed.length > 0 ? "need attention" : "all clear"}
        />
      </div>

      <h2 className="mb-3 mt-8 text-base font-semibold text-slate-900">Failed jobs</h2>
      <DataTable<FailedJob>
        rows={failed}
        rowKey={(r) => String(r.id)}
        emptyTitle="No failed jobs"
        emptyDescription="Jobs that crash land here with their error, so you can retry them after a fix."
        columns={[
          {
            key: "id",
            header: "ID",
            render: (r) => <span className="font-mono text-xs text-slate-700">{String(r.id)}</span>,
          },
          {
            key: "queue",
            header: "Queue",
            render: (r) => <span className="text-slate-700">{String(r.queue ?? "default")}</span>,
          },
          {
            key: "payload",
            header: "Payload",
            render: (r) => (
              <span className="block max-w-xs truncate font-mono text-xs text-slate-500" title={failedJobExcerpt(r).payload}>
                {failedJobExcerpt(r).payload}
              </span>
            ),
          },
          {
            key: "exception",
            header: "Error",
            render: (r) => (
              <span className="block max-w-md truncate text-xs text-red-700" title={failedJobExcerpt(r).exception}>
                {failedJobExcerpt(r).exception}
              </span>
            ),
          },
          {
            key: "failed_at",
            header: "Failed at",
            render: (r) => <span className="whitespace-nowrap text-slate-500">{formatDateInTz(r.failed_at)}</span>,
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-24",
            render: (r) => (
              <div className="flex justify-end">
                <Button
                  variant="secondary"
                  size="sm"
                  onClick={() => retry(r)}
                  loading={retrying === r.id}
                >
                  <RotateCcw className="h-3.5 w-3.5" aria-hidden />
                  Retry
                </Button>
              </div>
            ),
          },
        ]}
      />
    </>
  );
}
