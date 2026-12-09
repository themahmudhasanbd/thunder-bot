"use client";

import { useCallback, useEffect, useState } from "react";
import { Search } from "lucide-react";
import {
  api,
  friendlyError,
  displayName,
  type Conversation,
  type Workspace,
} from "@/lib/api";
import { metaOf, unwrapKey, type PageMeta } from "@/lib/domain";
import { useDebouncedValue } from "@/lib/useDebounced";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { Input, Field, Select } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { ErrorBanner } from "@/components/ErrorBanner";

export default function ConversationsPage() {
  const [rows, setRows] = useState<Conversation[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [workspaces, setWorkspaces] = useState<Workspace[]>([]);
  const [workspaceId, setWorkspaceId] = useState<string>("");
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
      if (workspaceId) params.set("workspace_id", workspaceId);
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      params.set("page", String(page));
      params.set("per_page", String(perPage));
      const res = await api<unknown>(`/api/admin/conversations?${params.toString()}`);
      setRows(unwrapKey<Conversation>(res, ["conversations"]));
      setMeta(metaOf(res));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
      setMeta(null);
    } finally {
      setLoading(false);
    }
  }, [workspaceId, status, debouncedSearch, page, perPage]);

  useEffect(() => {
    api<unknown>("/api/admin/workspaces")
      .then((r) => setWorkspaces(unwrapKey<Workspace>(r, ["workspaces"])))
      .catch(() => setWorkspaces([]));
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    setPage(1);
  }, [workspaceId, status, debouncedSearch, perPage]);

  return (
    <>
      <PageHeader
        title="Conversations"
        description="Every Messenger chat Thunder Bot is handling, across all workspaces."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-4 flex flex-wrap items-end gap-4">
        <div className="w-52 max-w-full">
          <Field label="Workspace">
            <Select
              value={workspaceId}
              onChange={(e) => setWorkspaceId(e.target.value)}
              aria-label="Filter by workspace"
            >
              <option value="">All workspaces</option>
              {workspaces.map((w) => (
                <option key={w.id} value={String(w.id)}>
                  {displayName(w.name)}
                </option>
              ))}
            </Select>
          </Field>
        </div>
        <div className="relative w-56 max-w-full pb-0">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search customer, message…"
            aria-label="Search conversations"
            className="pl-9"
          />
        </div>
        <div className="pb-1">
          <Tabs
            tabs={[
              { id: "all", label: "All" },
              { id: "open", label: "Open" },
              { id: "closed", label: "Closed" },
            ]}
            active={status}
            onChange={setStatus}
          />
        </div>
      </div>

      <DataTable<Conversation>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        onRowClick={(r) => (window.location.href = `/admin/conversations/${r.id}`)}
        meta={meta}
        onPage={setPage}
        onPerPage={setPerPage}
        emptyTitle="No conversations"
        emptyDescription="Chats from connected Facebook Pages will show up here as customers message in."
        columns={[
          {
            key: "customer",
            header: "Customer",
            render: (r) => <span className="font-medium text-slate-900">{displayName(r.customer_name, "Unknown")}</span>,
          },
          { key: "workspace", header: "Workspace", render: (r) => displayName(r.workspace_name, "—") },
          {
            key: "status",
            header: "Status",
            render: (r) => <Badge tone={statusTone(String(r.status ?? "open"))}>{String(r.status ?? "open")}</Badge>,
          },
          { key: "messages", header: "Messages", render: (r) => String(r.messages_count ?? "—") },
          {
            key: "last",
            header: "Last activity",
            render: (r) => <span className="whitespace-nowrap text-slate-500">{formatDateInTz(r.last_message_at ?? r.created_at)}</span>,
          },
        ]}
      />
    </>
  );
}
