"use client";

import { useCallback, useEffect, useState } from "react";
import { Megaphone, Plus, X } from "lucide-react";
import { api, friendlyError, type FbPage } from "@/lib/api";
import { useToast } from "@/components/ui/Toast";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { EmptyState } from "@/components/ui/EmptyState";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { Badge } from "@/components/ui/Badge";
import { Field, Input, Textarea } from "@/components/ui/Field";
import { cn } from "@/lib/cn";

interface BroadcastItem {
  id: string;
  name: string;
  message: string;
  segment: string;
  status: string;
  scheduled_at?: string | null;
  total_recipients: number;
  sent_count: number;
  failed_count: number;
  created_at: string;
  page?: { id: string; name: string };
}

const SEGMENTS = [
  { value: "all", label: "Everyone reachable (24h window)" },
  { value: "engaged_7d", label: "Active in last 7 days" },
  { value: "ordered", label: "Customers with orders" },
  { value: "no_order", label: "Chats with no order yet" },
];

function statusTone(status: string): "neutral" | "brand" | "success" | "warning" | "danger" | "info" {
  switch (status) {
    case "sent":
      return "success";
    case "sending":
      return "brand";
    case "scheduled":
      return "info";
    case "cancelled":
      return "neutral";
    default:
      return "warning";
  }
}

function segmentLabel(value: string): string {
  return SEGMENTS.find((s) => s.value === value)?.label ?? value;
}

export default function ClientBroadcastsPage() {
  const toast = useToast();
  const [broadcasts, setBroadcasts] = useState<BroadcastItem[]>([]);
  const [pages, setPages] = useState<FbPage[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [showForm, setShowForm] = useState(false);

  // Form state
  const [fName, setFName] = useState("");
  const [fPageId, setFPageId] = useState("");
  const [fSegment, setFSegment] = useState("all");
  const [fMessage, setFMessage] = useState("");
  const [fSchedule, setFSchedule] = useState(false);
  const [fScheduledAt, setFScheduledAt] = useState("");
  const [previewCount, setPreviewCount] = useState<number | null>(null);
  const [previewBusy, setPreviewBusy] = useState(false);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [bRes, pRes] = await Promise.all([
        api<{ data: BroadcastItem[] } | BroadcastItem[]>("/api/client/broadcasts"),
        api<{ data: FbPage[] } | FbPage[]>("/api/client/pages"),
      ]);
      const bList = Array.isArray(bRes) ? bRes : bRes.data ?? [];
      const pList = Array.isArray(pRes) ? pRes : pRes.data ?? [];
      setBroadcasts(bList);
      setPages(pList);
      if (pList.length > 0 && !fPageId) setFPageId(String(pList[0].id));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, [fPageId]);

  useEffect(() => {
    load();
  }, [load]);

  const preview = useCallback(async () => {
    if (!fPageId) return;
    setPreviewBusy(true);
    try {
      const res = await api<{ reachable_count: number }>("/api/client/broadcasts/preview", {
        method: "POST",
        body: JSON.stringify({ page_id: fPageId, segment: fSegment }),
      });
      setPreviewCount(res.reachable_count);
    } catch {
      setPreviewCount(null);
    } finally {
      setPreviewBusy(false);
    }
  }, [fPageId, fSegment]);

  useEffect(() => {
    if (showForm) preview();
  }, [showForm, preview]);

  const create = async () => {
    setFormError(null);
    if (!fName.trim() || !fMessage.trim() || !fPageId) {
      setFormError("Name, Page and message are required.");
      return;
    }
    setSaving(true);
    try {
      await api("/api/client/broadcasts", {
        method: "POST",
        body: JSON.stringify({
          name: fName.trim(),
          page_id: fPageId,
          segment: fSegment,
          message: fMessage.trim(),
          scheduled_at: fSchedule && fScheduledAt ? new Date(fScheduledAt).toISOString() : null,
        }),
      });
      setShowForm(false);
      setFName("");
      setFMessage("");
      setFSchedule(false);
      setFScheduledAt("");
      setPreviewCount(null);
      toast.success(fSchedule ? "Broadcast scheduled." : "Broadcast sent.");
      await load();
    } catch (e) {
      setFormError(friendlyError(e));
    } finally {
      setSaving(false);
    }
  };

  const cancel = async (id: string) => {
    try {
      await api(`/api/client/broadcasts/${id}/cancel`, { method: "POST" });
      toast.success("Broadcast cancelled.");
      await load();
    } catch (e) {
      const msg = friendlyError(e);
      setError(msg);
      toast.error(msg);
    }
  };

  return (
    <>
      <PageHeader
        title="Broadcasts"
        description="Send a message to a segment of your audience. Only chats inside Meta's 24-hour window can receive it."
        actions={
          <Button size="sm" onClick={() => setShowForm(true)}>
            <Plus className="h-4 w-4" aria-hidden /> New broadcast
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading broadcasts…" />
      ) : broadcasts.length === 0 && !showForm ? (
        <div className="rounded-xl border border-slate-200 bg-white">
          <EmptyState
            icon={Megaphone}
            title="No broadcasts yet"
            description="Announce a sale, restock or new arrival to the customers who can still hear you."
          />
        </div>
      ) : (
        <div className="grid gap-4">
          {broadcasts.map((b) => (
            <div key={b.id} className="rounded-xl border border-slate-200 bg-white p-5">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <div className="flex items-center gap-2">
                    <h3 className="text-base font-semibold text-slate-900">{b.name}</h3>
                    <Badge tone={statusTone(b.status)}>{b.status}</Badge>
                  </div>
                  <p className="mt-1 text-sm text-slate-500">
                    {segmentLabel(b.segment)}
                    {b.page?.name ? ` · ${b.page.name}` : ""}
                    {b.scheduled_at ? ` · scheduled ${new Date(b.scheduled_at).toLocaleString()}` : ""}
                  </p>
                </div>
                {(b.status === "scheduled" || b.status === "sending") && (
                  <Button variant="secondary" size="sm" onClick={() => cancel(b.id)}>
                    Cancel
                  </Button>
                )}
              </div>
              <p className="mt-3 line-clamp-2 text-sm text-slate-600">{b.message}</p>
              <div className="mt-3 flex gap-4 text-sm">
                <span className="text-slate-500">
                  <span className="font-semibold text-slate-900">{b.sent_count}</span> sent
                </span>
                {b.failed_count > 0 && (
                  <span className="text-slate-500">
                    <span className="font-semibold text-red-600">{b.failed_count}</span> failed
                  </span>
                )}
                <span className="text-slate-500">
                  <span className="font-semibold text-slate-900">{b.total_recipients}</span> recipients
                </span>
              </div>
            </div>
          ))}
        </div>
      )}

      {showForm && (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 p-4 sm:items-center">
          <div className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
            <div className="flex items-center justify-between">
              <h2 className="text-lg font-semibold text-slate-900">New broadcast</h2>
              <button
                onClick={() => setShowForm(false)}
                className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                aria-label="Close"
              >
                <X className="h-5 w-5" aria-hidden />
              </button>
            </div>

            {formError && (
              <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">
                {formError}
              </p>
            )}

            <div className="mt-4 grid gap-4">
              <Field label="Name" hint="For your reference only.">
                <Input
                  value={fName}
                  onChange={(e) => setFName(e.target.value)}
                  placeholder="e.g. Eid Sale announcement"
                />
              </Field>

              <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Page">
                  <select
                    value={fPageId}
                    onChange={(e) => setFPageId(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                  >
                    {pages.map((p) => (
                      <option key={String(p.id)} value={String(p.id)}>
                        {String(p.name ?? p.page_name ?? p.page_id ?? p.id)}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Audience">
                  <select
                    value={fSegment}
                    onChange={(e) => setFSegment(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                  >
                    {SEGMENTS.map((s) => (
                      <option key={s.value} value={s.value}>
                        {s.label}
                      </option>
                    ))}
                  </select>
                </Field>
              </div>

              <div
                className={cn(
                  "rounded-lg px-3 py-2 text-sm",
                  previewBusy
                    ? "bg-slate-50 text-slate-400"
                    : "bg-brand-50 text-brand-800"
                )}
              >
                {previewBusy
                  ? "Counting reachable chats…"
                  : previewCount === null
                    ? "Pick a Page and audience to see reach."
                    : `${previewCount} ${previewCount === 1 ? "chat" : "chats"} can receive this right now (24h window).`}
              </div>

              <Field label="Message" hint="Max 2000 characters. Sent as a plain Messenger text.">
                <Textarea
                  value={fMessage}
                  onChange={(e) => setFMessage(e.target.value)}
                  placeholder="Write your announcement…"
                  rows={4}
                />
              </Field>

              <div className="flex items-center gap-3">
                <input
                  id="bc-schedule"
                  type="checkbox"
                  checked={fSchedule}
                  onChange={(e) => setFSchedule(e.target.checked)}
                  className="h-4 w-4 rounded border-slate-300"
                />
                <label htmlFor="bc-schedule" className="text-sm font-medium text-slate-700">
                  Schedule for later
                </label>
              </div>

              {fSchedule && (
                <Field label="Send at">
                  <Input
                    type="datetime-local"
                    value={fScheduledAt}
                    onChange={(e) => setFScheduledAt(e.target.value)}
                  />
                </Field>
              )}
            </div>

            <div className="mt-6 flex justify-end gap-2">
              <Button variant="secondary" onClick={() => setShowForm(false)}>
                Cancel
              </Button>
              <Button onClick={create} disabled={saving}>
                {saving ? "Sending…" : fSchedule ? "Schedule broadcast" : "Send now"}
              </Button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
