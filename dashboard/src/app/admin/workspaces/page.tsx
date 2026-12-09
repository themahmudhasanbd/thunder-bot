"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { CreditCard, Plus, Trash2 } from "lucide-react";
import {api, unwrap, friendlyError, displayName, type Workspace} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { unwrapKey } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select, Textarea } from "@/components/ui/Field";
import { Sheet } from "@/components/ui/Sheet";
import { ConfirmDelete, Modal } from "@/components/ui/Modal";
import { ErrorBanner } from "@/components/ErrorBanner";
import { cn } from "@/lib/cn";

interface PlanSummary {
  id: string;
  name: string;
}

interface UsageInfo {
  plan: { id: string; name: string } | null;
  subscription: { status: string; ends_at: string | null } | null;
}

const SUB_STATUSES = ["trial", "active", "past_due", "cancelled", "expired"] as const;

const STATUS_STYLES: Record<string, string> = {
  trial: "bg-sky-50 text-sky-700 ring-sky-200",
  active: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  past_due: "bg-amber-50 text-amber-700 ring-amber-200",
  cancelled: "bg-slate-100 text-slate-600 ring-slate-200",
  expired: "bg-red-50 text-red-700 ring-red-200",
};

function toInputValue(iso: string | null): string {
  if (!iso) return "";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "";
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function toIso(local: string): string | null {
  const t = local.trim();
  if (!t) return null;
  const d = new Date(t);
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

export default function WorkspacesPage() {
  const [rows, setRows] = useState<Workspace[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [sheetOpen, setSheetOpen] = useState(false);
  const [name, setName] = useState("");
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [deleting, setDeleting] = useState<Workspace | null>(null);
  const [deleteBusy, setDeleteBusy] = useState(false);

  // Billing state
  const [plans, setPlans] = useState<PlanSummary[]>([]);
  const [usageMap, setUsageMap] = useState<Record<string, UsageInfo>>({});
  const [billingFor, setBillingFor] = useState<Workspace | null>(null);
  const [billForm, setBillForm] = useState({
    plan_id: "",
    status: "active",
    starts_at: "",
    ends_at: "",
    trial_ends_at: "",
    notes: "",
  });
  const [billError, setBillError] = useState<string | null>(null);
  const [billSaving, setBillSaving] = useState(false);

  // Cancel-subscription state
  const [cancelMode, setCancelMode] = useState<"end_of_cycle" | "immediate">("end_of_cycle");
  const [cancelReason, setCancelReason] = useState("too_expensive");
  const [cancelConfirm, setCancelConfirm] = useState(false);
  const [cancelBusy, setCancelBusy] = useState(false);
  const [cancelError, setCancelError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/admin/workspaces");
      const list = unwrap<Workspace>(res);
      setRows(list);
      // Load plan/subscription info per workspace (best-effort, in parallel).
      try {
        const [plansRes, ...usageResults] = await Promise.all([
          api<unknown>("/api/admin/plans").catch(() => null),
          ...list.map((w) =>
            api<UsageInfo>(`/api/admin/workspaces/${w.id}/usage`).catch(() => null)
          ),
        ]);
        if (plansRes) setPlans(unwrapKey<PlanSummary>(plansRes, ["plans"]));
        const map: Record<string, UsageInfo> = {};
        list.forEach((w, i) => {
          const u = usageResults[i];
          if (u) map[w.id] = u;
        });
        setUsageMap(map);
      } catch {
        /* billing info is best-effort */
      }
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setSaving(true);
    try {
      await api("/api/admin/workspaces", { method: "POST", body: JSON.stringify({ name: name.trim() }) });
      setName("");
      setSheetOpen(false);
      await load();
    } catch (err) {
      setFormError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;
    setDeleteBusy(true);
    try {
      await api(`/api/admin/workspaces/${deleting.id}`, { method: "DELETE" });
      setDeleting(null);
      await load();
    } catch (err) {
      setError(friendlyError(err));
      setDeleting(null);
    } finally {
      setDeleteBusy(false);
    }
  };

  const openBilling = (w: Workspace) => {
    const u = usageMap[w.id];
    const now = new Date();
    const in30 = new Date(now.getTime() + 30 * 86400000);
    setBillForm({
      plan_id: u?.plan?.id ?? "",
      status: u?.subscription?.status ?? "active",
      starts_at: toInputValue(now.toISOString()),
      ends_at: toInputValue(u?.subscription?.ends_at ?? in30.toISOString()),
      trial_ends_at: "",
      notes: "",
    });
    setBillError(null);
    setCancelConfirm(false);
    setCancelError(null);
    setCancelMode("end_of_cycle");
    setCancelReason("too_expensive");
    setBillingFor(w);
  };

  const saveBilling = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!billingFor) return;
    setBillError(null);
    setBillSaving(true);
    try {
      await api(`/api/admin/workspaces/${billingFor.id}/subscription`, {
        method: "PUT",
        body: JSON.stringify({
          plan_id: billForm.plan_id || null,
          status: billForm.status,
          starts_at: toIso(billForm.starts_at),
          ends_at: toIso(billForm.ends_at),
          trial_ends_at: toIso(billForm.trial_ends_at),
          notes: billForm.notes.trim() || null,
        }),
      });
      setBillingFor(null);
      await load();
    } catch (err) {
      setBillError(friendlyError(err));
    } finally {
      setBillSaving(false);
    }
  };

  const doCancelSubscription = async () => {
    if (!billingFor) return;
    setCancelBusy(true);
    setCancelError(null);
    try {
      await api(`/api/admin/workspaces/${billingFor.id}/subscription/cancel`, {
        method: "POST",
        body: JSON.stringify({ mode: cancelMode, reason: cancelReason }),
      });
      setCancelConfirm(false);
      setBillingFor(null);
      await load();
    } catch (err) {
      setCancelError(friendlyError(err));
    } finally {
      setCancelBusy(false);
    }
  };

  const renderPlan = (w: Workspace) => {
    const u = usageMap[w.id];
    if (!u) return <span className="text-slate-300">—</span>;
    const s = u.subscription?.status?.toLowerCase() ?? "";
    return (
      <div className="flex flex-col gap-1">
        <span className="font-medium text-slate-800">{u.plan?.name ?? "No plan"}</span>
        {u.subscription && (
          <span
            className={cn(
              "inline-flex w-fit items-center rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset",
              STATUS_STYLES[s] ?? "bg-slate-100 text-slate-600 ring-slate-200"
            )}
          >
            {u.subscription.status.replace(/_/g, " ")}
          </span>
        )}
      </div>
    );
  };

  return (
    <>
      <PageHeader
        title="Workspaces"
        description="Each workspace is one client business with its own pages, catalog, and AI persona."
        actions={
          <Button onClick={() => { setFormError(null); setSheetOpen(true); }}>
            <Plus className="h-4 w-4" aria-hidden />
            New workspace
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <DataTable<Workspace>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        onRowClick={(r) => (window.location.href = `/admin/workspaces/${r.id}`)}
        emptyTitle="No workspaces yet"
        emptyDescription="Create your first workspace to connect a Facebook Page and start automating its Messenger."
        emptyAction={
          <Button onClick={() => setSheetOpen(true)}>
            <Plus className="h-4 w-4" aria-hidden />
            New workspace
          </Button>
        }
        columns={[
          {
            key: "name",
            header: "Workspace",
            render: (r) => (
              <Link
                href={`/admin/workspaces/${r.id}`}
                onClick={(e) => e.stopPropagation()}
                className="font-medium text-brand-700 hover:text-brand-800 hover:underline"
              >
                {displayName(r.name)}
              </Link>
            ),
          },
          {
            key: "plan",
            header: "Plan",
            render: (r) => renderPlan(r),
          },
          {
            key: "pages",
            header: "Pages",
            render: (r) => String(r.pages_count ?? "—"),
          },
          {
            key: "conversations",
            header: "Conversations",
            render: (r) => String(r.conversations_count ?? "—"),
          },
          {
            key: "created",
            header: "Created",
            render: (r) => <span className="text-slate-500">{formatDateInTz(r.created_at)}</span>,
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-24",
            render: (r) => (
              <div className="flex items-center gap-1">
                <button
                  onClick={(e) => { e.stopPropagation(); openBilling(r); }}
                  aria-label={`Manage plan for ${r.name}`}
                  title="Manage plan / subscription"
                  className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                >
                  <CreditCard className="h-4 w-4" />
                </button>
                <button
                  onClick={(e) => { e.stopPropagation(); setDeleting(r); }}
                  aria-label={`Delete ${r.name}`}
                  className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </div>
            ),
          },
        ]}
      />

      <Sheet
        open={sheetOpen}
        onClose={() => setSheetOpen(false)}
        title="New workspace"
        description="A workspace holds one client's pages, product catalog, and bot personality."
      >
        <form onSubmit={create} className="space-y-4">
          <Field label="Workspace name" error={formError}>
            <Input
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="e.g. Dhaka Fashion House"
              required
              autoFocus
            />
          </Field>
          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="secondary" onClick={() => setSheetOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" loading={saving} disabled={!name.trim()}>
              Create workspace
            </Button>
          </div>
        </form>
      </Sheet>

      <Modal
        open={billingFor !== null}
        onClose={() => setBillingFor(null)}
        title={`Plan — ${billingFor?.name ?? ""}`}
      >
        <form onSubmit={saveBilling} className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Plan">
              <Select
                value={billForm.plan_id}
                onChange={(e) => setBillForm((f) => ({ ...f, plan_id: e.target.value }))}
              >
                <option value="">No plan</option>
                {plans.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="Status">
              <Select
                value={billForm.status}
                onChange={(e) => setBillForm((f) => ({ ...f, status: e.target.value }))}
              >
                {SUB_STATUSES.map((s) => (
                  <option key={s} value={s} className="capitalize">
                    {s.replace(/_/g, " ")}
                  </option>
                ))}
              </Select>
            </Field>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Starts at">
              <Input
                type="datetime-local"
                value={billForm.starts_at}
                onChange={(e) => setBillForm((f) => ({ ...f, starts_at: e.target.value }))}
              />
            </Field>
            <Field label="Ends at">
              <Input
                type="datetime-local"
                value={billForm.ends_at}
                onChange={(e) => setBillForm((f) => ({ ...f, ends_at: e.target.value }))}
              />
            </Field>
          </div>
          <Field label="Trial ends at" hint="Only for trial subscriptions">
            <Input
              type="datetime-local"
              value={billForm.trial_ends_at}
              onChange={(e) => setBillForm((f) => ({ ...f, trial_ends_at: e.target.value }))}
            />
          </Field>
          <Field label="Notes" hint="Internal note, e.g. manual bKash payment reference">
            <Textarea
              value={billForm.notes}
              onChange={(e) => setBillForm((f) => ({ ...f, notes: e.target.value }))}
              placeholder="Paid via bKash, TrxID …"
              rows={2}
            />
          </Field>
          {billError && (
            <p className="text-sm text-red-600" role="alert">
              {billError}
            </p>
          )}
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={() => setBillingFor(null)}>
              Cancel
            </Button>
            <Button type="submit" loading={billSaving} disabled={!billForm.plan_id}>
              Save subscription
            </Button>
          </div>
        </form>

        <div className="mt-6 border-t border-slate-200 pt-4">
          <h4 className="text-sm font-semibold text-red-800">Cancel subscription</h4>
          <p className="mt-1 text-xs text-slate-500">
            End of cycle keeps access until the period ends. Immediate cancels right away.
          </p>
          <div className="mt-3 space-y-3">
            <div className="flex flex-col gap-2">
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input
                  type="radio"
                  name="cancel-mode"
                  value="end_of_cycle"
                  checked={cancelMode === "end_of_cycle"}
                  onChange={() => setCancelMode("end_of_cycle")}
                  className="h-4 w-4 accent-red-600"
                />
                End of cycle (default)
              </label>
              <label className="flex items-center gap-2 text-sm text-slate-700">
                <input
                  type="radio"
                  name="cancel-mode"
                  value="immediate"
                  checked={cancelMode === "immediate"}
                  onChange={() => setCancelMode("immediate")}
                  className="h-4 w-4 accent-red-600"
                />
                Immediate
              </label>
            </div>
            <Field label="Reason">
              <Select value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}>
                <option value="too_expensive">Too expensive</option>
                <option value="switching_provider">Switching provider</option>
                <option value="business_closed">Business closed</option>
                <option value="missing_features">Missing features</option>
                <option value="other">Other</option>
              </Select>
            </Field>
            {cancelError && (
              <p className="text-sm text-red-600" role="alert">
                {cancelError}
              </p>
            )}
            {!cancelConfirm ? (
              <Button
                type="button"
                variant="secondary"
                onClick={() => { setCancelError(null); setCancelConfirm(true); }}
              >
                Cancel subscription…
              </Button>
            ) : (
              <div className="flex flex-wrap items-center gap-2 rounded-lg bg-red-50 p-3">
                <span className="text-sm text-red-800">
                  Cancel {billingFor?.name ?? "this workspace"}'s subscription{" "}
                  {cancelMode === "end_of_cycle" ? "at the end of the current cycle" : "immediately"}?
                </span>
                <Button type="button" variant="secondary" onClick={() => setCancelConfirm(false)}>
                  Keep
                </Button>
                <Button type="button" variant="danger" onClick={doCancelSubscription} loading={cancelBusy}>
                  Yes, cancel
                </Button>
              </div>
            )}
          </div>
        </div>
      </Modal>

      <ConfirmDelete
        open={deleting !== null}
        onClose={() => setDeleting(null)}
        onConfirm={confirmDelete}
        deleting={deleteBusy}
        title={`Delete “${deleting?.name ?? ""}”?`}
        description="The workspace, its pages, product sources, and conversation history will be permanently removed."
      />
    </>
  );
}
