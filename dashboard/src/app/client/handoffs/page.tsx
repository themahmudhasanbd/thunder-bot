"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { ArrowRight, CheckCheck, Search } from "lucide-react";
import {
  api,
  friendlyError,
  displayName,
  type ChatMessage,
  type Conversation,
  type ConversationDetail,
} from "@/lib/api";
import {
  handoffNotes,
  metaOf,
  relativeTime,
  unwrapKey,
  type ClientHandoff,
  type PageMeta,
} from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { useDebouncedValue } from "@/lib/useDebounced";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Input } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { Sheet } from "@/components/ui/Sheet";
import { ConfirmDialog } from "@/components/ui/Modal";
import { ConversationThread } from "@/components/ConversationThread";
import { ReplyBox } from "@/components/ReplyBox";
import { ErrorBanner } from "@/components/ErrorBanner";
import { EmptyState } from "@/components/ui/EmptyState";

function HandoffDetail({ handoff, onResolved }: { handoff: ClientHandoff; onResolved: () => void }) {
  const toast = useToast();
  const [conversation, setConversation] = useState<Conversation | null>(null);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [resolving, setResolving] = useState(false);
  const [resolveError, setResolveError] = useState<string | null>(null);

  const convoId = handoff.conversation_id ?? handoff.id;

  useEffect(() => {
    let alive = true;
    (async () => {
      setLoading(true);
      setError(null);
      try {
        const res = await api<ConversationDetail | ChatMessage[]>(
          `/api/client/conversations/${convoId}`
        );
        if (!alive) return;
        if (Array.isArray(res)) {
          setMessages(res);
        } else {
          setConversation(res.conversation);
          setMessages(Array.isArray(res.messages) ? res.messages : []);
        }
      } catch (e) {
        if (alive) setError(friendlyError(e));
      } finally {
        if (alive) setLoading(false);
      }
    })();
    return () => {
      alive = false;
    };
  }, [convoId]);

  const resolve = async () => {
    setResolving(true);
    setResolveError(null);
    try {
      await api(`/api/client/handoffs/${handoff.id}/resolve`, { method: "POST" });
      toast.success("Handoff marked resolved.");
      onResolved();
    } catch (e) {
      setResolveError(friendlyError(e));
    } finally {
      setResolving(false);
    }
  };

  const notes = handoffNotes(handoff);

  return (
    <div className="space-y-5">
      <div className="rounded-xl border border-amber-200 bg-amber-50 p-4">
        <p className="text-xs font-semibold uppercase tracking-wider text-amber-700">Why it was escalated</p>
        <p className="mt-1 text-sm text-amber-900">{notes || "No notes from the AI."}</p>
        <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-amber-700">
          <span>Waiting {relativeTime(handoff.last_message_at ?? handoff.created_at)}</span>
          {handoff.message_count !== undefined && <span>{handoff.message_count} messages</span>}
          {handoff.page_name && <span>via {handoff.page_name}</span>}
        </div>
      </div>

      {resolveError && (
        <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {resolveError}
        </p>
      )}

      <div>
        <h3 className="mb-2 text-sm font-semibold text-slate-900">Conversation snapshot</h3>
        {loading ? (
          <div className="space-y-3 rounded-xl border border-slate-200 p-5">
            {[0, 1, 2].map((i) => (
              <div key={i} className="h-12 animate-pulse rounded-lg bg-slate-100" />
            ))}
          </div>
        ) : error ? (
          <div className="rounded-xl border border-slate-200 bg-white p-5">
            <ErrorBanner message={error} />
            <Link
              href={`/client/conversations/${convoId}`}
              className="inline-flex items-center gap-1 text-sm font-medium text-brand-700 hover:text-brand-800"
            >
              Open full conversation
              <ArrowRight className="h-3.5 w-3.5" aria-hidden />
            </Link>
          </div>
        ) : messages.length === 0 ? (
          <div className="rounded-xl border border-slate-200 bg-white">
            <EmptyState
              title="No messages loaded"
              description="The conversation snapshot couldn't be fetched, but you can still reply below."
            />
          </div>
        ) : (
          <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div className="max-h-[38vh]">
              <ConversationThread messages={messages} />
            </div>
          </div>
        )}
      </div>

      <ReplyBox
        postPath={`/api/client/conversations/${convoId}/reply`}
        placeholder="Reply to the customer as a human…"
        onSent={(m) => setMessages((ms) => [...ms, m])}
      />

      <div className="flex items-center justify-between gap-3 border-t border-slate-100 pt-4">
        <Link
          href={`/client/conversations/${convoId}`}
          className="inline-flex items-center gap-1 text-sm font-medium text-brand-700 hover:text-brand-800"
        >
          Open full conversation
          <ArrowRight className="h-3.5 w-3.5" aria-hidden />
        </Link>
        <Button variant="secondary" size="sm" onClick={resolve} loading={resolving}>
          Mark resolved
        </Button>
      </div>
    </div>
  );
}

export default function ClientHandoffsPage() {
  const toast = useToast();
  const [rows, setRows] = useState<ClientHandoff[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [status, setStatus] = useState<string>("open");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(15);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<ClientHandoff | null>(null);
  const [checked, setChecked] = useState<Set<number>>(new Set());
  const [bulkOpen, setBulkOpen] = useState(false);
  const [bulkBusy, setBulkBusy] = useState(false);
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
      const res = await api<unknown>(`/api/client/handoffs?${params.toString()}`);
      setRows(unwrapKey<ClientHandoff>(res, ["handoffs"]));
      setMeta(metaOf(res));
      setChecked(new Set());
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

  const toggle = (id: number) => {
    setChecked((s) => {
      const next = new Set(s);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const toggleAll = () => {
    setChecked((s) => (s.size === rows.length && rows.length > 0 ? new Set() : new Set(rows.map((r) => r.id))));
  };

  const bulkResolve = async () => {
    setBulkBusy(true);
    try {
      const ids = [...checked];
      const res = await api<{ resolved?: number }>("/api/client/handoffs/bulk-resolve", {
        method: "POST",
        body: JSON.stringify({ ids }),
      });
      setBulkOpen(false);
      toast.success(`${res.resolved ?? ids.length} handoff${ids.length === 1 ? "" : "s"} marked resolved.`);
      await load();
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setBulkBusy(false);
    }
  };

  const openCount = rows.filter((r) => (r.status ?? "open").toLowerCase() !== "resolved").length;

  return (
    <>
      <PageHeader
        title="Handoffs"
        description="Chats the AI escalated to you — jump in before the customer waits too long."
        actions={
          openCount > 0 ? <Badge tone="warning">{openCount} waiting</Badge> : undefined
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative w-64 max-w-full">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search customer, notes…"
            aria-label="Search handoffs"
            className="pl-9"
          />
        </div>
        <Tabs
          tabs={[
            { id: "open", label: "Open" },
            { id: "resolved", label: "Resolved" },
            { id: "all", label: "All" },
          ]}
          active={status}
          onChange={setStatus}
        />
        {rows.length > 0 && (
          <label className="flex cursor-pointer items-center gap-2 text-sm text-slate-600">
            <input
              type="checkbox"
              checked={checked.size === rows.length && rows.length > 0}
              onChange={toggleAll}
              aria-label="Select all handoffs on this page"
              className="h-4 w-4 rounded border-slate-300 accent-brand-700"
            />
            Select all
          </label>
        )}
        {checked.size > 0 && (
          <Button size="sm" onClick={() => setBulkOpen(true)}>
            <CheckCheck className="h-4 w-4" aria-hidden />
            Mark {checked.size} resolved
          </Button>
        )}
      </div>

      <DataTable<ClientHandoff>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        onRowClick={(r) => setSelected(r)}
        meta={meta}
        onPage={setPage}
        onPerPage={setPerPage}
        emptyTitle="No handoff requests"
        emptyDescription="When the AI can't help a customer, it hands the chat to you. Those requests land here — and you'll get an email the moment one arrives."
        columns={[
          {
            key: "select",
            header: "",
            headerClassName: "w-10",
            render: (r) => (
              <input
                type="checkbox"
                checked={checked.has(r.id)}
                onChange={() => toggle(r.id)}
                onClick={(e) => e.stopPropagation()}
                aria-label={`Select handoff from ${displayName(r.customer_name, "customer")}`}
                className="h-4 w-4 rounded border-slate-300 accent-brand-700"
              />
            ),
          },
          {
            key: "customer",
            header: "Customer",
            render: (r) => (
              <span className="font-medium text-slate-900">
                {displayName(r.customer_name, r.psid ? `PSID ${r.psid}` : "Unknown")}
              </span>
            ),
          },
          { key: "page", header: "Page", render: (r) => displayName(r.page_name, "—") },
          {
            key: "waiting",
            header: "Waiting",
            render: (r) => (
              <span className="whitespace-nowrap text-slate-600" title={formatDateInTz(r.last_message_at ?? r.created_at)}>
                {relativeTime(r.last_message_at ?? r.created_at)}
              </span>
            ),
          },
          {
            key: "notes",
            header: "Notes",
            render: (r) => (
              <span className="block max-w-md truncate text-slate-600">{handoffNotes(r) || "—"}</span>
            ),
          },
          {
            key: "status",
            header: "Status",
            render: (r) => (
              <Badge tone={statusTone(String(r.status ?? "open"))}>{String(r.status ?? "open")}</Badge>
            ),
          },
        ]}
      />

      <Sheet
        open={selected !== null}
        onClose={() => setSelected(null)}
        title={selected ? displayName(selected.customer_name, "Handoff") : "Handoff"}
        description={selected ? formatDateInTz(selected.last_message_at ?? selected.created_at) : undefined}
      >
        {selected && (
          <HandoffDetail
            handoff={selected}
            onResolved={() => {
              setSelected(null);
              load();
            }}
          />
        )}
      </Sheet>

      <ConfirmDialog
        open={bulkOpen}
        onClose={() => setBulkOpen(false)}
        onConfirm={bulkResolve}
        title="Mark handoffs resolved?"
        message={`${checked.size} handoff${checked.size === 1 ? "" : "s"} will be marked resolved. The customers won't be notified.`}
        confirmLabel="Mark resolved"
        loading={bulkBusy}
      />
    </>
  );
}
