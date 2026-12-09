"use client";

import { useCallback, useEffect, useState } from "react";
import { Search } from "lucide-react";
import { api, friendlyError, displayName, type Handoff } from "@/lib/api";
import { metaOf, unwrapKey, type PageMeta } from "@/lib/domain";
import { useDebouncedValue } from "@/lib/useDebounced";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { Input } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { ErrorBanner } from "@/components/ErrorBanner";

export default function HandoffsPage() {
  const [rows, setRows] = useState<Handoff[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [status, setStatus] = useState<string>("all");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(15);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const debouncedSearch = useDebouncedValue(search, 400);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = new URLSearchParams();
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      params.set("page", String(page));
      params.set("per_page", String(perPage));
      const res = await api<unknown>(`/api/admin/handoffs?${params.toString()}`);
      setRows(unwrapKey<Handoff>(res, ["handoffs"]));
      setMeta(metaOf(res));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
      setMeta(null);
    } finally {
      setLoading(false);
    }
  }, [status, debouncedSearch, page, perPage]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    setPage(1);
  }, [status, debouncedSearch, perPage]);

  return (
    <>
      <PageHeader
        title="Handoffs"
        description="Chats the AI escalated to a human — jump in before the customer waits too long."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative w-64 max-w-full">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search customer, reason…"
            aria-label="Search handoffs"
            className="pl-9"
          />
        </div>
        <Tabs
          tabs={[
            { id: "all", label: "All" },
            { id: "open", label: "Open" },
            { id: "resolved", label: "Resolved" },
          ]}
          active={status}
          onChange={setStatus}
        />
      </div>

      <DataTable<Handoff>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        meta={meta}
        onPage={setPage}
        onPerPage={setPerPage}
        emptyTitle="No handoff requests"
        emptyDescription="When the AI can't help a customer, it hands the chat to a human. Those requests land here."
        columns={[
          {
            key: "customer",
            header: "Customer",
            render: (r) => <span className="font-medium text-slate-900">{displayName(r.customer_name, "Unknown")}</span>,
          },
          { key: "workspace", header: "Workspace", render: (r) => displayName(r.workspace_name, "—") },
          {
            key: "reason",
            header: "Reason",
            render: (r) => <span className="block max-w-md truncate">{displayName(r.reason ?? r.notes, "—")}</span>,
          },
          {
            key: "status",
            header: "Status",
            render: (r) => <Badge tone={statusTone(String(r.status ?? "pending"))}>{String(r.status ?? "pending")}</Badge>,
          },
          {
            key: "created",
            header: "Requested",
            render: (r) => <span className="whitespace-nowrap text-slate-500">{formatDateInTz(r.created_at)}</span>,
          },
        ]}
      />
    </>
  );
}
