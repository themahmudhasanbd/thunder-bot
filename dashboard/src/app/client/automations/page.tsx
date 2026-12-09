"use client";

import { useCallback, useEffect, useState } from "react";
import { Plus, Trash2, X, Zap } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { EmptyState } from "@/components/ui/EmptyState";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { Badge } from "@/components/ui/Badge";
import { DataTable } from "@/components/ui/DataTable";
import { relativeTime } from "@/lib/domain";
import { Field, Input, Textarea } from "@/components/ui/Field";
import { cn } from "@/lib/cn";

interface Trigger {
  id: string;
  keyword: string;
  match_type: "contains" | "exact";
  response_text?: string | null;
  drip_sequence_id?: string | null;
  drip_sequence?: { id: string; name: string } | null;
  skip_ai: boolean;
  is_active: boolean;
  priority: number;
}

interface DripStep {
  step_order: number;
  delay_minutes: number;
  message: string;
}

interface Sequence {
  id: string;
  name: string;
  cancel_on_reply: boolean;
  is_active: boolean;
  steps: DripStep[];
  enrollments_count?: number;
}

function delayLabel(minutes: number): string {
  if (minutes < 60) return `${minutes}m`;
  if (minutes < 1440) return `${Math.round(minutes / 60)}h`;
  return `${Math.round(minutes / 1440)}d`;
}

interface CommentDmLog {
  id: string;
  commenter_name?: string | null;
  post_id?: string | null;
  matched_keyword?: string | null;
  message_sent: boolean;
  skip_reason?: string | null;
  created_at: string;
}

function skipReasonLabel(reason?: string | null): string {
  switch (reason) {
    case "disabled":
      return "Automation off";
    case "no_keyword":
      return "No keyword match";
    case "rate_limited":
      return "Rate limited (1 DM / 24h)";
    case "send_failed":
      return "Send failed";
    default:
      return reason ?? "Skipped";
  }
}

function CommentDmLogsTab() {
  const [logs, setLogs] = useState<CommentDmLog[]>([]);
  const [status, setStatus] = useState<"all" | "sent" | "skipped">("all");
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = new URLSearchParams({ page: String(page) });
      if (status !== "all") params.set("status", status);
      const res = await api<{
        data: CommentDmLog[];
        meta: { current_page: number; last_page: number; total: number };
      }>(`/api/client/automations/comment-dms?${params.toString()}`);
      setLogs(res.data ?? []);
      setLastPage(res.meta?.last_page ?? 1);
      setTotal(res.meta?.total ?? 0);
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, [status, page]);

  useEffect(() => {
    load();
  }, [load]);

  const changeStatus = (next: "all" | "sent" | "skipped") => {
    setStatus(next);
    setPage(1);
  };

  return (
    <div>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-slate-500">
          {total} {total === 1 ? "entry" : "entries"} &middot; keyword-triggered private
          replies to Page post comments
        </p>
        <div className="flex gap-2">
          {(["all", "sent", "skipped"] as const).map((f) => (
            <button
              key={f}
              onClick={() => changeStatus(f)}
              className={cn(
                "rounded-lg px-3 py-1.5 text-sm font-medium",
                status === f
                  ? "bg-brand-600 text-white"
                  : "bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
              )}
            >
              {f === "all" ? "All" : f === "sent" ? "Sent" : "Skipped"}
            </button>
          ))}
        </div>
      </div>

      {error && <ErrorBanner message={error} onRetry={load} />}

      <DataTable<CommentDmLog>
        columns={[
          {
            key: "commenter",
            header: "Commenter",
            render: (r) => (
              <span className="font-medium text-slate-900">{r.commenter_name || "—"}</span>
            ),
          },
          {
            key: "keyword",
            header: "Keyword",
            render: (r) =>
              r.matched_keyword ? (
                <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-700">
                  {r.matched_keyword}
                </span>
              ) : (
                <span className="text-slate-400">—</span>
              ),
          },
          {
            key: "status",
            header: "Status",
            render: (r) =>
              r.message_sent ? (
                <Badge tone="success">Sent</Badge>
              ) : (
                <span>
                  <Badge tone="warning">Skipped</Badge>
                  <span className="mt-1 block text-xs text-slate-500">
                    {skipReasonLabel(r.skip_reason)}
                  </span>
                </span>
              ),
          },
          {
            key: "post",
            header: "Post",
            render: (r) =>
              r.post_id ? (
                <span className="font-mono text-xs text-slate-500" title={r.post_id}>
                  {r.post_id.length > 22 ? `${r.post_id.slice(0, 22)}…` : r.post_id}
                </span>
              ) : (
                <span className="text-slate-400">—</span>
              ),
          },
          {
            key: "time",
            header: "Time",
            render: (r) => (
              <span className="whitespace-nowrap text-slate-500">
                {relativeTime(r.created_at)}
              </span>
            ),
          },
        ]}
        rows={logs}
        rowKey={(r) => r.id}
        loading={loading}
        emptyTitle="No comment activity yet"
        emptyDescription="When someone comments with a trigger keyword, the private reply (or skip) will appear here."
      />

      {lastPage > 1 && (
        <div className="mt-4 flex items-center justify-between">
          <p className="text-sm text-slate-500">
            Page {page} of {lastPage}
          </p>
          <div className="flex gap-2">
            <Button
              variant="secondary"
              size="sm"
              disabled={page <= 1}
              onClick={() => setPage((n) => n - 1)}
            >
              Previous
            </Button>
            <Button
              variant="secondary"
              size="sm"
              disabled={page >= lastPage}
              onClick={() => setPage((n) => n + 1)}
            >
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}

export default function ClientAutomationsPage() {
  const [tab, setTab] = useState<"triggers" | "sequences" | "comment-dms">("triggers");
  const [triggers, setTriggers] = useState<Trigger[]>([]);
  const [sequences, setSequences] = useState<Sequence[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  // Trigger form
  const [showTriggerForm, setShowTriggerForm] = useState(false);
  const [tKeyword, setTKeyword] = useState("");
  const [tMatch, setTMatch] = useState<"contains" | "exact">("contains");
  const [tResponse, setTResponse] = useState("");
  const [tSequenceId, setTSequenceId] = useState("");
  const [tSaving, setTSaving] = useState(false);
  const [tError, setTError] = useState<string | null>(null);

  // Sequence form
  const [showSeqForm, setShowSeqForm] = useState(false);
  const [sName, setSName] = useState("");
  const [sCancelOnReply, setSCancelOnReply] = useState(true);
  const [sSteps, setSSteps] = useState<DripStep[]>([
    { step_order: 0, delay_minutes: 60, message: "" },
  ]);
  const [sSaving, setSSaving] = useState(false);
  const [sError, setSError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [tRes, sRes] = await Promise.all([
        api<{ data: Trigger[] } | Trigger[]>("/api/client/automations/triggers"),
        api<{ data: Sequence[] } | Sequence[]>("/api/client/automations/sequences"),
      ]);
      setTriggers(Array.isArray(tRes) ? tRes : tRes.data ?? []);
      setSequences(Array.isArray(sRes) ? sRes : sRes.data ?? []);
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const createTrigger = async () => {
    setTError(null);
    if (!tKeyword.trim()) {
      setTError("Keyword is required.");
      return;
    }
    if (!tResponse.trim() && !tSequenceId) {
      setTError("Give the trigger a reply message, a drip sequence, or both.");
      return;
    }
    setTSaving(true);
    try {
      await api("/api/client/automations/triggers", {
        method: "POST",
        body: JSON.stringify({
          keyword: tKeyword.trim(),
          match_type: tMatch,
          response_text: tResponse.trim() || null,
          drip_sequence_id: tSequenceId || null,
        }),
      });
      setShowTriggerForm(false);
      setTKeyword("");
      setTResponse("");
      setTSequenceId("");
      await load();
    } catch (e) {
      setTError(friendlyError(e));
    } finally {
      setTSaving(false);
    }
  };

  const toggleTrigger = async (t: Trigger) => {
    try {
      await api(`/api/client/automations/triggers/${t.id}`, {
        method: "PATCH",
        body: JSON.stringify({ is_active: !t.is_active }),
      });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    }
  };

  const deleteTrigger = async (id: string) => {
    if (!confirm("Delete this trigger?")) return;
    try {
      await api(`/api/client/automations/triggers/${id}`, { method: "DELETE" });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    }
  };

  const createSequence = async () => {
    setSError(null);
    if (!sName.trim()) {
      setSError("Sequence name is required.");
      return;
    }
    const steps = sSteps.filter((s) => s.message.trim());
    if (steps.length === 0) {
      setSError("Add at least one step with a message.");
      return;
    }
    setSSaving(true);
    try {
      await api("/api/client/automations/sequences", {
        method: "POST",
        body: JSON.stringify({
          name: sName.trim(),
          cancel_on_reply: sCancelOnReply,
          steps: steps.map((s) => ({
            delay_minutes: Math.max(1, s.delay_minutes || 60),
            message: s.message.trim(),
          })),
        }),
      });
      setShowSeqForm(false);
      setSName("");
      setSCancelOnReply(true);
      setSSteps([{ step_order: 0, delay_minutes: 60, message: "" }]);
      await load();
    } catch (e) {
      setSError(friendlyError(e));
    } finally {
      setSSaving(false);
    }
  };

  const toggleSequence = async (s: Sequence) => {
    try {
      await api(`/api/client/automations/sequences/${s.id}`, {
        method: "PATCH",
        body: JSON.stringify({ is_active: !s.is_active }),
      });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    }
  };

  const deleteSequence = async (id: string) => {
    if (!confirm("Delete this sequence? Active enrollments will be cancelled.")) return;
    try {
      await api(`/api/client/automations/sequences/${id}`, { method: "DELETE" });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    }
  };

  const addStep = () =>
    setSSteps((prev) => [...prev, { step_order: prev.length, delay_minutes: 1440, message: "" }]);

  return (
    <>
      <PageHeader
        title="Automations"
        description="Keyword auto-replies and timed drip sequences. Drips only send inside Meta's 24-hour window."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-6 flex gap-2">
        {(["triggers", "sequences", "comment-dms"] as const).map((t) => (
          <button
            key={t}
            onClick={() => setTab(t)}
            className={cn(
              "rounded-lg px-4 py-2 text-sm font-medium",
              tab === t
                ? "bg-brand-600 text-white"
                : "bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
            )}
          >
            {t === "triggers" ? "Keyword triggers" : t === "sequences" ? "Drip sequences" : "Comment DMs"}
          </button>
        ))}
      </div>

      {loading ? (
        <LoadingPanel label="Loading automations…" />
      ) : tab === "triggers" ? (
        <>
          <div className="mb-4 flex justify-end">
            <Button size="sm" onClick={() => setShowTriggerForm(true)}>
              <Plus className="h-4 w-4" aria-hidden /> Add trigger
            </Button>
          </div>
          {triggers.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-white">
              <EmptyState
                icon={Zap}
                title="No keyword triggers"
                description="Auto-reply when customers type words like “offer”, “delivery charge” or “দাম”."
              />
            </div>
          ) : (
            <div className="grid gap-3">
              {triggers.map((t) => (
                <div
                  key={t.id}
                  className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4"
                >
                  <div>
                    <div className="flex items-center gap-2">
                      <span className="font-mono text-sm font-semibold text-slate-900">
                        “{t.keyword}”
                      </span>
                      <Badge tone="info">{t.match_type}</Badge>
                      {!t.is_active && <Badge tone="neutral">off</Badge>}
                    </div>
                    <p className="mt-1 text-sm text-slate-500">
                      {t.response_text ? "Instant reply" : ""}
                      {t.response_text && t.drip_sequence ? " + " : ""}
                      {t.drip_sequence ? `Starts drip “${t.drip_sequence.name}”` : ""}
                      {!t.response_text && !t.drip_sequence ? "No action" : ""}
                    </p>
                  </div>
                  <div className="flex items-center gap-2">
                    <Button variant="secondary" size="sm" onClick={() => toggleTrigger(t)}>
                      {t.is_active ? "Disable" : "Enable"}
                    </Button>
                    <Button variant="secondary" size="sm" onClick={() => deleteTrigger(t.id)}>
                      <Trash2 className="h-4 w-4" aria-hidden />
                    </Button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </>
      ) : tab === "sequences" ? (
        <>
          <div className="mb-4 flex justify-end">
            <Button size="sm" onClick={() => setShowSeqForm(true)}>
              <Plus className="h-4 w-4" aria-hidden /> New sequence
            </Button>
          </div>
          {sequences.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-white">
              <EmptyState
                icon={Zap}
                title="No drip sequences"
                description="Follow up automatically — a reminder after an hour, a nudge tomorrow."
              />
            </div>
          ) : (
            <div className="grid gap-4">
              {sequences.map((s) => (
                <div key={s.id} className="rounded-xl border border-slate-200 bg-white p-5">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                      <div className="flex items-center gap-2">
                        <h3 className="text-base font-semibold text-slate-900">{s.name}</h3>
                        {!s.is_active && <Badge tone="neutral">off</Badge>}
                        {s.cancel_on_reply && <Badge tone="info">stops on reply</Badge>}
                      </div>
                      <p className="mt-1 text-sm text-slate-500">
                        {s.steps.length} {s.steps.length === 1 ? "step" : "steps"}
                        {(s.enrollments_count ?? 0) > 0 &&
                          ` · ${s.enrollments_count} active`}
                      </p>
                    </div>
                    <div className="flex items-center gap-2">
                      <Button variant="secondary" size="sm" onClick={() => toggleSequence(s)}>
                        {s.is_active ? "Disable" : "Enable"}
                      </Button>
                      <Button variant="secondary" size="sm" onClick={() => deleteSequence(s.id)}>
                        <Trash2 className="h-4 w-4" aria-hidden />
                      </Button>
                    </div>
                  </div>
                  <ol className="mt-3 space-y-2">
                    {s.steps.map((step) => (
                      <li key={step.step_order} className="flex gap-3 text-sm">
                        <span className="shrink-0 rounded bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-600">
                          +{delayLabel(step.delay_minutes)}
                        </span>
                        <span className="line-clamp-2 text-slate-600">{step.message}</span>
                      </li>
                    ))}
                  </ol>
                </div>
              ))}
            </div>
          )}
        </>
      ) : (
        <CommentDmLogsTab />
      )}

      {/* Trigger dialog */}
      {showTriggerForm && (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 p-4 sm:items-center">
          <div className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
            <div className="flex items-center justify-between">
              <h2 className="text-lg font-semibold text-slate-900">Add keyword trigger</h2>
              <button
                onClick={() => setShowTriggerForm(false)}
                className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                aria-label="Close"
              >
                <X className="h-5 w-5" aria-hidden />
              </button>
            </div>
            {tError && (
              <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">
                {tError}
              </p>
            )}
            <div className="mt-4 grid gap-4">
              <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Keyword" hint="e.g. offer, দাম">
                  <Input value={tKeyword} onChange={(e) => setTKeyword(e.target.value)} />
                </Field>
                <Field label="Match">
                  <select
                    value={tMatch}
                    onChange={(e) => setTMatch(e.target.value as "contains" | "exact")}
                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                  >
                    <option value="contains">Contains</option>
                    <option value="exact">Exact message</option>
                  </select>
                </Field>
              </div>
              <Field label="Instant reply" hint="Sent immediately. Leave empty to only start a drip.">
                <Textarea
                  value={tResponse}
                  onChange={(e) => setTResponse(e.target.value)}
                  rows={3}
                  placeholder="Thanks for asking about our offer…"
                />
              </Field>
              <Field label="Start drip sequence" hint="Optional follow-up series.">
                <select
                  value={tSequenceId}
                  onChange={(e) => setTSequenceId(e.target.value)}
                  className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                >
                  <option value="">None</option>
                  {sequences
                    .filter((s) => s.is_active)
                    .map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name}
                      </option>
                    ))}
                </select>
              </Field>
            </div>
            <div className="mt-6 flex justify-end gap-2">
              <Button variant="secondary" onClick={() => setShowTriggerForm(false)}>
                Cancel
              </Button>
              <Button onClick={createTrigger} disabled={tSaving}>
                {tSaving ? "Saving…" : "Add trigger"}
              </Button>
            </div>
          </div>
        </div>
      )}

      {/* Sequence dialog */}
      {showSeqForm && (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 p-4 sm:items-center">
          <div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
            <div className="flex items-center justify-between">
              <h2 className="text-lg font-semibold text-slate-900">New drip sequence</h2>
              <button
                onClick={() => setShowSeqForm(false)}
                className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                aria-label="Close"
              >
                <X className="h-5 w-5" aria-hidden />
              </button>
            </div>
            {sError && (
              <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">
                {sError}
              </p>
            )}
            <div className="mt-4 grid gap-4">
              <Field label="Name" hint="e.g. Browse follow-up">
                <Input value={sName} onChange={(e) => setSName(e.target.value)} />
              </Field>
              <div className="flex items-center gap-3">
                <input
                  id="seq-cancel-reply"
                  type="checkbox"
                  checked={sCancelOnReply}
                  onChange={(e) => setSCancelOnReply(e.target.checked)}
                  className="h-4 w-4 rounded border-slate-300"
                />
                <label htmlFor="seq-cancel-reply" className="text-sm font-medium text-slate-700">
                  Stop the sequence when the customer replies
                </label>
              </div>
              <div className="grid gap-3">
                {sSteps.map((step, i) => (
                  <div key={i} className="rounded-xl border border-slate-200 p-3">
                    <div className="mb-2 flex items-center justify-between">
                      <span className="text-sm font-medium text-slate-700">Step {i + 1}</span>
                      <div className="flex items-center gap-1 text-sm text-slate-500">
                        <span>after</span>
                        <input
                          type="number"
                          min={1}
                          max={10080}
                          value={step.delay_minutes}
                          onChange={(e) =>
                            setSSteps((prev) =>
                              prev.map((s, j) =>
                                j === i ? { ...s, delay_minutes: Number(e.target.value) } : s
                              )
                            )
                          }
                          className="w-20 rounded-md border border-slate-300 px-2 py-1 text-sm"
                        />
                        <span>min</span>
                      </div>
                    </div>
                    <Textarea
                      value={step.message}
                      onChange={(e) =>
                        setSSteps((prev) =>
                          prev.map((s, j) => (j === i ? { ...s, message: e.target.value } : s))
                        )
                      }
                      rows={2}
                      placeholder="Message for this step…"
                    />
                  </div>
                ))}
              </div>
              <Button variant="secondary" size="sm" onClick={addStep}>
                <Plus className="h-4 w-4" aria-hidden /> Add step
              </Button>
            </div>
            <div className="mt-6 flex justify-end gap-2">
              <Button variant="secondary" onClick={() => setShowSeqForm(false)}>
                Cancel
              </Button>
              <Button onClick={createSequence} disabled={sSaving}>
                {sSaving ? "Saving…" : "Create sequence"}
              </Button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
