"use client";

import { Suspense, useCallback, useEffect, useState } from "react";
import { useSearchParams } from "next/navigation";
import { Search } from "lucide-react";
import { api, friendlyError, displayName, type Conversation } from "@/lib/api";
import { metaOf, unwrapKey, type PageMeta } from "@/lib/domain";
import { useDebouncedValue } from "@/lib/useDebounced";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { Input } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";

function ConversationsInner() {
  const searchParams = useSearchParams();
  const [rows, setRows] = useState<Conversation[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [channel, setChannel] = useState<"all" | "messenger" | "instagram">("all");
  const [status, setStatus] = useState<string>("all");
  const [search, setSearch] = useState(searchParams.get("search") ?? "");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(15);
  const debouncedSearch = useDebouncedValue(search, 400);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = new URLSearchParams();
      if (channel !== "all") params.set("channel", channel);
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      params.set("page", String(page));
      params.set("per_page", String(perPage));
      const res = await api<unknown>(`/api/client/conversations?${params.toString()}`);
      setRows(unwrapKey<Conversation>(res, ["conversations"]));
      setMeta(metaOf(res));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
      setMeta(null);
    } finally {
      setLoading(false);
    }
  }, [channel, status, debouncedSearch, page, perPage]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    setPage(1);
  }, [channel, status, debouncedSearch, perPage]);

  return (
    <>
      <PageHeader
        title="Conversations"
        description="Chats Thunder Bot is having with your customers right now."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative w-64 max-w-full">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search customer, message…"
            aria-label="Search conversations"
            className="pl-9"
          />
        </div>
        <Tabs
          tabs={[
            { id: "all", label: "All" },
            { id: "open", label: "Open" },
            { id: "closed", label: "Closed" },
          ]}
          active={status}
          onChange={setStatus}
        />
        <div className="flex gap-2">
          {(
            [
              { key: "all", label: "All channels" },
              { key: "messenger", label: "Messenger" },
              { key: "instagram", label: "Instagram" },
            ] as const
          ).map((t) => (
            <button
              key={t.key}
              type="button"
              onClick={() => setChannel(t.key)}
              className={
                channel === t.key
                  ? "rounded-full bg-brand-700 px-4 py-1.5 text-sm font-medium text-white"
                  : "rounded-full bg-slate-100 px-4 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-200"
              }
            >
              {t.label}
            </button>
          ))}
        </div>
      </div>

      <DataTable<Conversation>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        onRowClick={(r) => (window.location.href = `/client/conversations/${r.id}`)}
        meta={meta}
        onPage={setPage}
        onPerPage={setPerPage}
        emptyTitle="No conversations yet"
        emptyDescription="When customers message your Facebook Page, Thunder Bot replies instantly and the chats appear here."
        columns={[
          {
            key: "customer",
            header: "Customer",
            render: (r) => <span className="font-medium text-slate-900">{displayName(r.customer_name, "Unknown")}</span>,
          },
          {
            key: "status",
            header: "Status",
            render: (r) => <Badge tone={statusTone(String(r.status ?? "open"))}>{String(r.status ?? "open")}</Badge>,
          },
          {
            key: "channel",
            header: "Channel",
            render: (r) => {
              const ch = String(r.channel ?? "messenger");
              return (
                <Badge tone={ch === "instagram" ? "info" : "neutral"}>
                  {ch === "instagram" ? "Instagram" : "Messenger"}
                </Badge>
              );
            },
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

export default function ClientConversationsPage() {
  return (
    <Suspense fallback={<LoadingPanel label="Loading conversations…" />}>
      <ConversationsInner />
    </Suspense>
  );
}
