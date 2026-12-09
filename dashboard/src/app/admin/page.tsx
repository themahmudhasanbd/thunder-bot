"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Building2, Globe, HandHelping, MessagesSquare } from "lucide-react";
import {api, unwrap, friendlyError, displayName, type Conversation, type Handoff, type Workspace} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { StatCard } from "@/components/ui/StatCard";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { ErrorBanner } from "@/components/ErrorBanner";

interface Stats {
  workspaces: number | null;
  pages: number | null;
  conversations: number | null;
  handoffsOpen: number | null;
}

const needsAttention = (h: Handoff) => {
  const s = String(h.status ?? "pending").toLowerCase();
  return ["pending", "open", "new", "attention"].includes(s);
};

export default function AdminOverviewPage() {
  const [stats, setStats] = useState<Stats>({ workspaces: null, pages: null, conversations: null, handoffsOpen: null });
  const [recent, setRecent] = useState<Conversation[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    const [ws, convos, handoffs] = await Promise.allSettled([
      api<unknown>("/api/admin/workspaces"),
      api<unknown>("/api/admin/conversations"),
      api<unknown>("/api/admin/handoffs"),
    ]);

    if (ws.status === "rejected" || convos.status === "rejected") {
      setError(friendlyError(ws.status === "rejected" ? ws.reason : (convos as PromiseRejectedResult).reason));
    }

    // No top-level pages endpoint exists; sum the per-workspace counts instead.
    const workspaces = ws.status === "fulfilled" ? unwrap<Workspace>(ws.value) : null;
    setStats({
      workspaces: workspaces ? workspaces.length : null,
      pages: workspaces
        ? workspaces.reduce((n, w) => n + (typeof w.pages_count === "number" ? w.pages_count : 0), 0)
        : null,
      conversations: convos.status === "fulfilled" ? unwrap<Conversation>(convos.value).length : null,
      handoffsOpen:
        handoffs.status === "fulfilled" ? unwrap<Handoff>(handoffs.value).filter(needsAttention).length : null,
    });
    setRecent(convos.status === "fulfilled" ? unwrap<Conversation>(convos.value).slice(0, 8) : []);
    setLoading(false);
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const val = (n: number | null) => (n === null ? "—" : String(n));

  return (
    <>
      <PageHeader
        title="Overview"
        description="Everything happening across your Thunder Bot workspaces."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Workspaces" value={val(stats.workspaces)} icon={Building2} href="/admin/workspaces" />
        <StatCard label="Connected pages" value={val(stats.pages)} icon={Globe} />
        <StatCard label="Conversations" value={val(stats.conversations)} icon={MessagesSquare} href="/admin/conversations" />
        <StatCard
          label="Handoffs needing attention"
          value={val(stats.handoffsOpen)}
          icon={HandHelping}
          href="/admin/handoffs"
          deltaTone={stats.handoffsOpen ? "down" : "flat"}
          delta={stats.handoffsOpen ? "needs a human" : undefined}
        />
      </div>

      <div className="mt-8">
        <div className="mb-3 flex items-center justify-between">
          <h2 className="text-base font-semibold text-slate-900">Recent conversations</h2>
          <Link href="/admin/conversations" className="text-sm font-medium text-brand-700 hover:text-brand-800">
            View all
          </Link>
        </div>
        <DataTable<Conversation>
          loading={loading}
          rows={recent}
          rowKey={(r) => r.id}
          onRowClick={(r) => (window.location.href = `/admin/conversations/${r.id}`)}
          emptyTitle="No conversations yet"
          emptyDescription="When customers message a connected Facebook Page, their conversations will appear here."
          columns={[
            {
              key: "customer",
              header: "Customer",
              render: (r) => (
                <span className="font-medium text-slate-900">{displayName(r.customer_name, "Unknown")}</span>
              ),
            },
            {
              key: "workspace",
              header: "Workspace",
              render: (r) => displayName(r.workspace_name, "—"),
            },
            {
              key: "status",
              header: "Status",
              render: (r) => <Badge tone={statusTone(String(r.status ?? "open"))}>{String(r.status ?? "open")}</Badge>,
            },
            {
              key: "messages",
              header: "Messages",
              render: (r) => String(r.messages_count ?? "—"),
            },
            {
              key: "last",
              header: "Last activity",
              render: (r) => <span className="text-slate-500">{formatDateInTz(r.last_message_at ?? r.created_at)}</span>,
            },
          ]}
        />
      </div>
    </>
  );
}
