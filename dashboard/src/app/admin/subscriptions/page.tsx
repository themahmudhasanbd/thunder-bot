"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import {api, friendlyError} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { unwrapKey } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { DataTable } from "@/components/ui/DataTable";
import { EmptyState } from "@/components/ui/EmptyState";
import { cn } from "@/lib/cn";

interface Subscription {
  id: string;
  workspace: { id: string; name: string };
  plan: { id: string; name: string } | null;
  status: string;
  starts_at: string | null;
  ends_at: string | null;
}

const STATUSES = ["all", "trial", "active", "past_due", "cancelled", "expired"] as const;

const STATUS_STYLES: Record<string, string> = {
  trial: "bg-sky-50 text-sky-700 ring-sky-200",
  active: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  past_due: "bg-amber-50 text-amber-700 ring-amber-200",
  cancelled: "bg-slate-100 text-slate-600 ring-slate-200",
  expired: "bg-red-50 text-red-700 ring-red-200",
};

function StatusChip({ status }: { status: string }) {
  const s = status.toLowerCase();
  return (
    <span
      className={cn(
        "inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize ring-1 ring-inset",
        STATUS_STYLES[s] ?? "bg-slate-100 text-slate-600 ring-slate-200"
      )}
    >
      {status.replace(/_/g, " ")}
    </span>
  );
}

export default function AdminSubscriptionsPage() {
  const [rows, setRows] = useState<Subscription[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [status, setStatus] = useState<(typeof STATUSES)[number]>("all");

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const qs = status === "all" ? "" : `?status=${status}`;
      const res = await api<unknown>(`/api/admin/subscriptions${qs}`);
      setRows(unwrapKey<Subscription>(res, ["subscriptions"]));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, [status]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <>
      <PageHeader
        title="Subscriptions"
        description="Every workspace's billing subscription, across all plans."
      />

      <div className="mb-4 flex flex-wrap gap-2">
        {STATUSES.map((s) => (
          <button
            key={s}
            onClick={() => setStatus(s)}
            className={cn(
              "rounded-full px-3 py-1.5 text-sm font-medium capitalize ring-1 ring-inset transition",
              status === s
                ? "bg-brand-700 text-white ring-brand-700"
                : "bg-white text-slate-600 ring-slate-200 hover:bg-slate-50"
            )}
          >
            {s.replace(/_/g, " ")}
          </button>
        ))}
      </div>

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading subscriptions…" />
      ) : rows.length === 0 ? (
        <EmptyState
          title="No subscriptions"
          description={
            status === "all"
              ? "No workspace has a subscription yet. Assign a plan from the Workspaces page."
              : `No ${status.replace(/_/g, " ")} subscriptions.`
          }
        />
      ) : (
        <DataTable<Subscription>
          rows={rows}
          rowKey={(r) => r.id}
          columns={[
            {
              key: "workspace",
              header: "Workspace",
              render: (r) => (
                <Link
                  href={`/admin/workspaces/${r.workspace.id}`}
                  className="font-medium text-brand-700 hover:text-brand-800 hover:underline"
                >
                  {r.workspace.name}
                </Link>
              ),
            },
            {
              key: "plan",
              header: "Plan",
              render: (r) => r.plan?.name ?? <span className="text-slate-400">—</span>,
            },
            {
              key: "status",
              header: "Status",
              render: (r) => <StatusChip status={r.status} />,
            },
            {
              key: "starts",
              header: "Started",
              render: (r) => (
                <span className="text-slate-500">{formatDateInTz(r.starts_at ?? undefined)}</span>
              ),
            },
            {
              key: "ends",
              header: "Ends",
              render: (r) => (
                <span className="text-slate-500">{formatDateInTz(r.ends_at ?? undefined)}</span>
              ),
            },
          ]}
        />
      )}
    </>
  );
}
