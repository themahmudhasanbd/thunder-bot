"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { ArrowRight, BookPlus, CheckCheck, MessageCircleQuestion, Search } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { metaOf, unwrapKey, type PageMeta, type UnansweredItem } from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { useDebouncedValue } from "@/lib/useDebounced";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Input } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { ConfirmDialog } from "@/components/ui/Modal";
import { ErrorBanner } from "@/components/ErrorBanner";

export default function ClientUnansweredPage() {
  const toast = useToast();
  const [items, setItems] = useState<UnansweredItem[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [filter, setFilter] = useState("open");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(15);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [resolving, setResolving] = useState<number | null>(null);
  const [promoting, setPromoting] = useState<number | null>(null);
  const [rowError, setRowError] = useState<string | null>(null);
  const [checked, setChecked] = useState<Set<number>>(new Set());
  const [bulkOpen, setBulkOpen] = useState(false);
  const [bulkBusy, setBulkBusy] = useState(false);
  const debouncedSearch = useDebouncedValue(search, 400);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = new URLSearchParams();
      if (filter === "open") params.set("status", "open");
      else if (filter === "resolved") params.set("status", "resolved");
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      params.set("page", String(page));
      params.set("per_page", String(perPage));
      const res = await api<unknown>(`/api/client/unanswered?${params.toString()}`);
      setItems(unwrapKey<UnansweredItem>(res, ["items"]));
      setMeta(metaOf(res));
      setChecked(new Set());
    } catch (e) {
      setError(friendlyError(e));
      setItems([]);
      setMeta(null);
    } finally {
      setLoading(false);
    }
  }, [filter, debouncedSearch, page, perPage]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    setPage(1);
  }, [filter, debouncedSearch, perPage]);

  const resolve = async (item: UnansweredItem) => {
    setResolving(item.id);
    setRowError(null);
    try {
      await api(`/api/client/unanswered/${item.id}/resolve`, { method: "POST" });
      toast.success("Marked resolved.");
      await load();
    } catch (e) {
      setRowError(friendlyError(e));
    } finally {
      setResolving(null);
    }
  };

  const promoteFaq = async (item: UnansweredItem) => {
    setPromoting(item.id);
    setRowError(null);
    try {
      await api(`/api/client/unanswered/${item.id}/promote-faq`, { method: "POST" });
      toast.success("Added to the knowledge base — the AI will answer it next time.");
      await load();
    } catch (e) {
      setRowError(friendlyError(e));
    } finally {
      setPromoting(null);
    }
  };

  const toggle = (id: number) => {
    setChecked((s) => {
      const next = new Set(s);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const toggleAll = () => {
    setChecked((s) => (s.size === items.length && items.length > 0 ? new Set() : new Set(items.map((i) => i.id))));
  };

  const bulkResolve = async () => {
    setBulkBusy(true);
    try {
      const ids = [...checked];
      const res = await api<{ resolved?: number }>("/api/client/unanswered/bulk-resolve", {
        method: "POST",
        body: JSON.stringify({ ids }),
      });
      setBulkOpen(false);
      toast.success(`${res.resolved ?? ids.length} question${ids.length === 1 ? "" : "s"} marked resolved.`);
      await load();
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setBulkBusy(false);
    }
  };

  const openCount = filter === "open" ? items.filter((i) => !i.resolved).length : undefined;

  return (
    <>
      <PageHeader
        title="Unanswered questions"
        description="Questions the AI couldn't answer confidently. Teach it by adding them to your knowledge base — or reply yourself."
        actions={typeof openCount === "number" && openCount > 0 ? <Badge tone="warning">{openCount} open</Badge> : undefined}
      />

      {error && <ErrorBanner message={error} onRetry={load} />}
      {rowError && (
        <p className="mb-6 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {rowError}
        </p>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative w-64 max-w-full">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search questions…"
            aria-label="Search unanswered questions"
            className="pl-9"
          />
        </div>
        <Tabs
          tabs={[
            { id: "open", label: "Open" },
            { id: "resolved", label: "Resolved" },
            { id: "all", label: "All" },
          ]}
          active={filter}
          onChange={setFilter}
        />
        {items.length > 0 && (
          <label className="flex cursor-pointer items-center gap-2 text-sm text-slate-600">
            <input
              type="checkbox"
              checked={checked.size === items.length && items.length > 0}
              onChange={toggleAll}
              aria-label="Select all questions on this page"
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

      <DataTable<UnansweredItem>
        loading={loading}
        rows={items}
        rowKey={(r) => r.id}
        meta={meta}
        onPage={setPage}
        onPerPage={setPerPage}
        emptyTitle={filter === "open" ? "Nothing unanswered" : "Nothing here"}
        emptyDescription={
          filter === "open"
            ? "The AI is answering everything confidently. New gaps will appear here automatically."
            : "No questions match this filter."
        }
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
                aria-label={`Select question: ${String(r.question ?? "").slice(0, 60)}`}
                className="h-4 w-4 rounded border-slate-300 accent-brand-700"
              />
            ),
          },
          {
            key: "question",
            header: "Question",
            render: (r) => (
              <span className="block max-w-xl font-medium text-slate-900">
                {r.question || <span className="italic text-slate-400">(empty)</span>}
              </span>
            ),
          },
          {
            key: "conversation",
            header: "Conversation",
            render: (r) =>
              r.conversation_id ? (
                <Link
                  href={`/client/conversations/${r.conversation_id}`}
                  className="inline-flex items-center gap-1 text-sm font-medium text-brand-700 hover:text-brand-800"
                  onClick={(e) => e.stopPropagation()}
                >
                  View chat
                  <ArrowRight className="h-3.5 w-3.5" aria-hidden />
                </Link>
              ) : (
                <span className="text-slate-400">—</span>
              ),
          },
          {
            key: "asked",
            header: "Asked",
            render: (r) => <span className="whitespace-nowrap text-slate-500">{formatDateInTz(r.created_at)}</span>,
          },
          {
            key: "status",
            header: "Status",
            render: (r) => (
              <Badge tone={r.resolved ? "success" : "warning"}>
                {r.resolved ? "Resolved" : "Open"}
              </Badge>
            ),
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-56",
            render: (r) =>
              !r.resolved ? (
                <div className="flex justify-end gap-2">
                  <Button
                    variant="secondary"
                    size="sm"
                    onClick={() => promoteFaq(r)}
                    loading={promoting === r.id}
                    title="Add this question to the knowledge base so the AI answers it next time"
                  >
                    <BookPlus className="h-3.5 w-3.5" aria-hidden />
                    Add to FAQ
                  </Button>
                  <Button
                    variant="secondary"
                    size="sm"
                    onClick={() => resolve(r)}
                    loading={resolving === r.id}
                  >
                    Mark resolved
                  </Button>
                </div>
              ) : null,
          },
        ]}
      />

      <div className="mt-4 flex items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
        <MessageCircleQuestion className="mt-0.5 h-5 w-5 shrink-0 text-slate-400" aria-hidden />
        <p>
          Tip: use <span className="font-medium">Add to FAQ</span> to teach the AI a question once — or copy it into{" "}
          <Link href="/client/product-source" className="font-medium text-brand-700 hover:text-brand-800">
            Product source → Knowledge base
          </Link>{" "}
          with the right answer.
        </p>
      </div>

      <ConfirmDialog
        open={bulkOpen}
        onClose={() => setBulkOpen(false)}
        onConfirm={bulkResolve}
        title="Mark questions resolved?"
        message={`${checked.size} question${checked.size === 1 ? "" : "s"} will be marked resolved.`}
        confirmLabel="Mark resolved"
        loading={bulkBusy}
      />
    </>
  );
}
