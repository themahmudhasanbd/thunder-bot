"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { AlertTriangle, CreditCard, Info, Wallet } from "lucide-react";
import {api, friendlyError} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select } from "@/components/ui/Field";
import { Modal } from "@/components/ui/Modal";
import { Tabs } from "@/components/ui/Tabs";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { EmptyState } from "@/components/ui/EmptyState";
import { cn } from "@/lib/cn";

/* ------------------------------------------------------------------ types */

interface UsageItem {
  metric: string;
  label: string;
  used: number;
  limit: number | null;
  unit: string;
  pct?: number | null;
  warning?: boolean;
  critical?: boolean;
  resets_at?: string | null;
}

interface OverdueInvoice {
  number: string;
  amount: number | string;
  due_at?: string | null;
}

interface SubHistory {
  plan_name: string;
  status: string;
  starts_at?: string | null;
  ends_at?: string | null;
}

interface BillingData {
  plan: { id: string; name: string; price_monthly: string | number; currency: string } | null;
  subscription: { status: string; ends_at: string | null } | null;
  usage: UsageItem[];
  over_limit: boolean;
  has_overdue?: boolean;
  overdue_invoices?: OverdueInvoice[];
  subscription_history?: SubHistory[];
  uddoktapay_enabled?: boolean;
}

interface Invoice {
  id: string;
  number: string;
  plan?: { name: string } | null;
  period_start?: string | null;
  period_end?: string | null;
  amount: number | string;
  status: string;
  due_at?: string | null;
  paid_at?: string | null;
}

interface Receipt {
  id: string;
  number: string;
  invoice_number?: string | null;
  amount: number | string;
  method?: string | null;
  trx_id?: string | null;
  verified_at?: string | null;
}

interface PaymentInstructions {
  bkash?: string;
  nagad?: string;
  rocket?: string;
  note?: string;
}

const STATUS_STYLES: Record<string, string> = {
  trial: "bg-sky-50 text-sky-700 ring-sky-200",
  active: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  past_due: "bg-amber-50 text-amber-700 ring-amber-200",
  cancelled: "bg-slate-100 text-slate-600 ring-slate-200",
  expired: "bg-red-50 text-red-700 ring-red-200",
  draft: "bg-slate-100 text-slate-600 ring-slate-200",
  issued: "bg-sky-50 text-sky-700 ring-sky-200",
  paid: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  void: "bg-slate-100 text-slate-500 ring-slate-200",
};

function money(v: number | string | null | undefined): string {
  if (v === null || v === undefined || v === "") return "—";
  const n = Number(v);
  return Number.isNaN(n) ? "—" : `৳${n.toLocaleString("en-US")}`;
}

function StatusChip({ status }: { status: string | null | undefined }) {
  const s = (status ?? "").toLowerCase();
  return (
    <span
      className={cn(
        "inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize ring-1 ring-inset",
        STATUS_STYLES[s] ?? "bg-slate-100 text-slate-600 ring-slate-200"
      )}
    >
      {(status ?? "—").replace(/_/g, " ")}
    </span>
  );
}

function UsageMeter({ item }: { item: UsageItem }) {
  const limit: number | null = item.limit ?? null;
  const unlimited = limit === null;
  const computed = unlimited || !limit ? 0 : Math.min(100, (item.used / limit) * 100);
  const pct = item.pct ?? computed;
  const critical = item.critical ?? (!unlimited && limit !== null && item.used >= limit);
  const warning = !critical && (item.warning ?? (pct >= 80));
  return (
    <div
      className={cn(
        "rounded-xl border bg-white p-4",
        critical ? "border-red-200" : warning ? "border-amber-200" : "border-slate-200"
      )}
    >
      <div className="flex items-baseline justify-between gap-2">
        <span className="text-sm font-medium text-slate-700">{item.label}</span>
        <span className="text-sm text-slate-500">
          <span
            className={cn(
              "font-semibold",
              critical ? "text-red-600" : warning ? "text-amber-700" : "text-slate-900"
            )}
          >
            {item.used.toLocaleString()}
          </span>
          {" / "}
          {unlimited ? "Unlimited" : limit?.toLocaleString()}
          {item.unit ? ` ${item.unit}` : ""}
        </span>
      </div>
      <div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100">
        <div
          className={cn(
            "h-full rounded-full",
            critical ? "bg-red-500" : warning ? "bg-amber-400" : "bg-brand-600"
          )}
          style={{ width: unlimited ? "100%" : `${Math.min(100, pct)}%` }}
        />
      </div>
      {warning && !critical && (
        <p className="mt-1.5 text-xs text-amber-700">
          80% used — resets {item.resets_at ? formatDateInTz(item.resets_at) : "next month"} or upgrade.
        </p>
      )}
    </div>
  );
}

/* ------------------------------------------------------- I've-paid modal */

const PAY_METHODS = ["bkash", "nagad", "rocket"] as const;

function PaidModal({
  open,
  onClose,
  invoices,
  onSubmitted,
}: {
  open: boolean;
  onClose: () => void;
  invoices: Invoice[];
  onSubmitted: (msg: string) => void;
}) {
  const unpaid = invoices.filter((i) => !["paid", "void"].includes((i.status ?? "").toLowerCase()));
  const [form, setForm] = useState({
    invoice_id: "",
    method: "bkash",
    trx_id: "",
    sender_msisdn: "",
    amount: "",
  });
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (open) {
      setForm({
        invoice_id: unpaid[0]?.id ?? "",
        method: "bkash",
        trx_id: "",
        sender_msisdn: "",
        amount: unpaid[0] ? String(unpaid[0].amount) : "",
      });
      setError(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const pickInvoice = (id: string) => {
    const inv = unpaid.find((i) => i.id === id);
    setForm((f) => ({
      ...f,
      invoice_id: id,
      amount: inv ? String(inv.amount) : f.amount,
    }));
  };

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.invoice_id || !form.trx_id.trim() || !form.sender_msisdn.trim() || !form.amount) {
      setError("Invoice, TrxID, sender number, and amount are all required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api("/api/client/payment-claims", {
        method: "POST",
        body: JSON.stringify({
          invoice_id: form.invoice_id,
          method: form.method,
          trx_id: form.trx_id.trim(),
          sender_msisdn: form.sender_msisdn.trim(),
          amount: Number(form.amount),
        }),
      });
      onClose();
      onSubmitted(
        "Payment claim submitted! The Thunder Nexus team will verify your TrxID and activate your plan."
      );
    } catch (err) {
      const e2 = err as { status?: number; message?: string };
      if (e2?.status === 409) {
        setError(
          "This TrxID was already submitted. Check the number and try again, or contact Thunder Nexus."
        );
      } else {
        setError(friendlyError(err));
      }
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="I've paid"
      description="Submit your payment details. We'll verify the TrxID and activate your plan."
    >
      {unpaid.length === 0 ? (
        <p className="text-sm text-slate-500">
          You have no open invoices right now. Nothing to pay.
        </p>
      ) : (
        <form onSubmit={submit} className="space-y-4">
          <Field label="Invoice">
            <Select value={form.invoice_id} onChange={(e) => pickInvoice(e.target.value)} required>
              {unpaid.map((i) => (
                <option key={i.id} value={i.id}>
                  {i.number} — {money(i.amount)}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Payment method">
            <Select value={form.method} onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}>
              {PAY_METHODS.map((m) => (
                <option key={m} value={m} className="capitalize">
                  {m}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Transaction ID (TrxID)" hint="From your bKash/Nagad/Rocket confirmation SMS">
            <Input
              value={form.trx_id}
              onChange={(e) => setForm((f) => ({ ...f, trx_id: e.target.value }))}
              placeholder="e.g. 9HXK2M4P7Q"
              className="font-mono"
              required
              autoFocus
            />
          </Field>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Sender number">
              <Input
                value={form.sender_msisdn}
                onChange={(e) => setForm((f) => ({ ...f, sender_msisdn: e.target.value }))}
                placeholder="01XXXXXXXXX"
                className="font-mono"
                required
              />
            </Field>
            <Field label="Amount (৳)">
              <Input
                type="number"
                min="0"
                step="0.01"
                value={form.amount}
                onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
                required
              />
            </Field>
          </div>
          {error && (
            <p className="text-sm text-red-600" role="alert">
              {error}
            </p>
          )}
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={onClose}>
              Cancel
            </Button>
            <Button type="submit" loading={saving}>
              Submit claim
            </Button>
          </div>
        </form>
      )}
    </Modal>
  );
}

/* ------------------------------------------------------------------ page */

const CLIENT_TABS = [
  { id: "overview", label: "Overview" },
  { id: "invoices", label: "Invoices" },
  { id: "receipts", label: "Receipts" },
  { id: "history", label: "Plan history" },
];

export default function ClientBillingPage() {
  const [tab, setTab] = useState("overview");
  const [data, setData] = useState<BillingData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [invoices, setInvoices] = useState<Invoice[]>([]);
  const [receipts, setReceipts] = useState<Receipt[]>([]);
  const [instructions, setInstructions] = useState<PaymentInstructions>({});
  const [paidOpen, setPaidOpen] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [uddoktapayEnabled, setUddoktapayEnabled] = useState(false);
  const [payingId, setPayingId] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<BillingData>("/api/client/billing");
      setData(res);
      // Defensive: backend flag may not be deployed yet — missing flag hides "Pay online".
      setUddoktapayEnabled(res?.uddoktapay_enabled === true);
    } catch (e) {
      setError(friendlyError(e));
      setData(null);
    } finally {
      setLoading(false);
    }
    try {
      const inv = await api<unknown>("/api/client/invoices");
      const r = inv as { invoices?: Invoice[]; uddoktapay_enabled?: boolean } | Invoice[];
      setInvoices(Array.isArray(r) ? r : r.invoices ?? []);
      if (!Array.isArray(r) && r.uddoktapay_enabled === true) setUddoktapayEnabled(true);
    } catch {
      /* optional */
    }
    try {
      const rec = await api<unknown>("/api/client/receipts");
      const r = rec as { receipts?: Receipt[] } | Receipt[];
      setReceipts(Array.isArray(r) ? r : r.receipts ?? []);
    } catch {
      /* optional */
    }
    try {
      const ins = await api<{ instructions?: PaymentInstructions }>(
        "/api/client/billing/payment-instructions"
      );
      setInstructions(ins?.instructions ?? {});
    } catch {
      /* optional */
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const status = data?.subscription?.status?.toLowerCase() ?? "";
  const overdue = data?.overdue_invoices ?? [];
  const hasOverdue = data?.has_overdue ?? overdue.length > 0;
  const overdueTotal = overdue.reduce((a, i) => a + Number(i.amount ?? 0), 0);
  const openInvoice = useMemo(
    () => invoices.find((i) => !["paid", "void"].includes((i.status ?? "").toLowerCase())),
    [invoices]
  );
  const warnItems = (data?.usage ?? []).filter((u) => {
    const limit = u.limit ?? null;
    if (limit === null) return false;
    const pct = u.pct ?? (limit === 0 ? 0 : (u.used / limit) * 100);
    return !u.critical && (u.warning ?? pct >= 80) && !(u.critical ?? u.used >= limit);
  });

  const isPayOnlineEligible = (i: Invoice) =>
    uddoktapayEnabled && ["issued", "draft"].includes((i.status ?? "").toLowerCase());

  const payOnline = async (inv: Invoice) => {
    setPayingId(inv.id);
    setNotice(null);
    try {
      const res = await api<{ payment_url?: string }>(
        `/api/client/invoices/${inv.id}/pay-online`,
        { method: "POST" }
      );
      if (res?.payment_url) {
        window.open(res.payment_url, "_blank", "noopener");
      } else {
        setNotice(
          "Online payment could not be started. Please try again, or pay via bKash/Nagad/Rocket."
        );
      }
    } catch (e) {
      const st = (e as { status?: number })?.status;
      if (st === 503) {
        setNotice(
          "Online payment is not enabled yet — please pay via bKash/Nagad/Rocket and submit your TrxID."
        );
      } else {
        // 422/404 carry the API's message; refresh so the list reflects the invoice state.
        setNotice(friendlyError(e));
        if (st === 422 || st === 404) load();
      }
    } finally {
      setPayingId(null);
    }
  };

  return (
    <>
      <PageHeader
        title="Billing"
        description="Your plan, usage, invoices, and payment history."
        actions={
          <Button onClick={() => setPaidOpen(true)}>
            <Wallet className="h-4 w-4" aria-hidden />
            I've paid
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}
      {notice && (
        <div
          className="mb-4 flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4"
          role="status"
        >
          <Info className="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" aria-hidden />
          <p className="text-sm text-emerald-800">{notice}</p>
        </div>
      )}

      {loading ? (
        <LoadingPanel label="Loading billing…" />
      ) : !data ? (
        <EmptyState title="No billing info" description="Could not load your billing details." />
      ) : (
        <>
          {hasOverdue && (
            <div
              className="mb-4 flex items-start gap-3 rounded-xl border border-red-300 bg-red-50 p-4"
              role="alert"
            >
              <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-red-600" aria-hidden />
              <div>
                <p className="text-sm font-semibold text-red-800">Payment overdue</p>
                <p className="mt-0.5 text-sm text-red-700">
                  {overdue.length > 0
                    ? `${overdue.map((i) => i.number).join(", ")} — total ${money(overdueTotal)} due.`
                    : "You have overdue invoices."}{" "}
                  Pay via the instructions below, then tap “I've paid”.
                </p>
              </div>
            </div>
          )}

          {data.over_limit && (
            <div
              className="mb-4 flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4"
              role="alert"
            >
              <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-red-600" aria-hidden />
              <div>
                <p className="text-sm font-semibold text-red-800">You've hit your plan limit</p>
                <p className="mt-0.5 text-sm text-red-700">
                  Contact Thunder Nexus to upgrade your plan and keep your assistant running.
                </p>
              </div>
            </div>
          )}

          {warnItems.length > 0 && !data.over_limit && (
            <div
              className="mb-4 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4"
              role="alert"
            >
              <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" aria-hidden />
              <div>
                <p className="text-sm font-semibold text-amber-800">Usage warning</p>
                <p className="mt-0.5 text-sm text-amber-700">
                  {warnItems.map((u) => u.label).join(", ")} {warnItems.length === 1 ? "is" : "are"}{" "}
                  80% used. Upgrade to avoid interruption, or usage resets next month.
                </p>
              </div>
            </div>
          )}

          <Tabs tabs={CLIENT_TABS} active={tab} onChange={setTab} />

          <div className="mt-6">
            {tab === "overview" && (
              <>
                <div className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
                  <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex items-center gap-4">
                      <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-brand-700 text-white">
                        <CreditCard className="h-6 w-6" aria-hidden />
                      </div>
                      <div>
                        <h2 className="text-lg font-semibold text-slate-900">
                          {data.plan?.name ?? "No plan"}
                        </h2>
                        {data.plan && (
                          <p className="text-sm text-slate-500">
                            ৳{Number(data.plan.price_monthly).toLocaleString()} / month
                          </p>
                        )}
                      </div>
                    </div>
                    {data.subscription && <StatusChip status={data.subscription.status} />}
                  </div>
                  {data.subscription?.ends_at && (
                    <p className="mt-3 text-sm text-slate-500">
                      {status === "trial" ? "Trial ends" : "Renews"}:{" "}
                      <span className="font-medium text-slate-700">
                        {formatDateInTz(data.subscription.ends_at)}
                      </span>
                    </p>
                  )}
                </div>

                <div className="mt-6 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
                  <h3 className="text-sm font-semibold text-slate-900">How to pay</h3>
                  <p className="mt-1 text-sm text-slate-500">
                    Send money to a Thunder Nexus merchant number, then tap “I've paid” with your
                    TrxID.
                  </p>
                  <div className="mt-3 grid gap-3 sm:grid-cols-3">
                    {[
                      { label: "bKash", value: instructions.bkash },
                      { label: "Nagad", value: instructions.nagad },
                      { label: "Rocket", value: instructions.rocket },
                    ].map(
                      (m) =>
                        m.value && (
                          <div key={m.label} className="rounded-lg bg-slate-50 p-3">
                            <p className="text-xs font-medium uppercase text-slate-400">{m.label}</p>
                            <p className="mt-0.5 font-mono text-sm font-semibold text-slate-800">
                              {m.value}
                            </p>
                          </div>
                        )
                    )}
                  </div>
                  {!instructions.bkash && !instructions.nagad && !instructions.rocket && (
                    <p className="mt-3 text-sm text-slate-400">
                      Payment numbers not published yet — message Thunder Nexus for payment details.
                    </p>
                  )}
                  {instructions.note && (
                    <p className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
                      {instructions.note}
                    </p>
                  )}
                  {openInvoice && (
                    <p className="mt-3 text-sm text-slate-600">
                      Current open invoice:{" "}
                      <span className="font-mono font-medium">{openInvoice.number}</span> —{" "}
                      <span className="font-semibold">{money(openInvoice.amount)}</span>
                      {openInvoice.due_at && (
                        <span className="text-slate-500"> (due {formatDateInTz(openInvoice.due_at)})</span>
                      )}
                    </p>
                  )}
                  <div className="mt-4">
                    <Button onClick={() => setPaidOpen(true)}>
                      <Wallet className="h-4 w-4" aria-hidden />
                      I've paid
                    </Button>
                  </div>
                </div>

                <h3 className="mt-6 text-sm font-semibold text-slate-900">This month's usage</h3>
                {data.usage.length === 0 ? (
                  <p className="mt-2 text-sm text-slate-500">No usage tracked yet.</p>
                ) : (
                  <div className="mt-3 grid gap-4 sm:grid-cols-2">
                    {data.usage.map((u) => (
                      <UsageMeter key={u.metric} item={u} />
                    ))}
                  </div>
                )}
              </>
            )}

            {tab === "invoices" && (
              <DataTable<Invoice>
                loading={false}
                rows={invoices}
                rowKey={(r) => r.id}
                emptyTitle="No invoices"
                emptyDescription="Invoices for your plan periods will appear here."
                columns={[
                  {
                    key: "number",
                    header: "Invoice",
                    render: (r) => (
                      <span className="font-mono font-medium text-slate-800">{r.number}</span>
                    ),
                  },
                  {
                    key: "plan",
                    header: "Plan",
                    render: (r) => <span className="text-slate-600">{r.plan?.name ?? "—"}</span>,
                  },
                  {
                    key: "period",
                    header: "Period",
                    render: (r) => (
                      <span className="text-slate-500">
                        {r.period_start ? formatDateInTz(r.period_start).split(",")[0] : "—"}
                        {" → "}
                        {r.period_end ? formatDateInTz(r.period_end).split(",")[0] : "—"}
                      </span>
                    ),
                  },
                  {
                    key: "amount",
                    header: "Amount",
                    render: (r) => (
                      <span className="font-semibold text-slate-900">{money(r.amount)}</span>
                    ),
                  },
                  {
                    key: "status",
                    header: "Status",
                    render: (r) => <StatusChip status={r.status} />,
                  },
                  {
                    key: "due",
                    header: "Due",
                    render: (r) => (
                      <span className="text-slate-500">
                        {r.due_at ? formatDateInTz(r.due_at) : "—"}
                      </span>
                    ),
                  },
                  {
                    key: "actions",
                    header: "Pay",
                    render: (r) =>
                      isPayOnlineEligible(r) ? (
                        <Button
                          size="sm"
                          variant="secondary"
                          disabled={payingId === r.id}
                          loading={payingId === r.id}
                          onClick={() => payOnline(r)}
                        >
                          {payingId === r.id ? "Redirecting…" : "Pay online"}
                        </Button>
                      ) : (
                        <span className="text-slate-400">—</span>
                      ),
                  },
                ]}
              />
            )}

            {tab === "receipts" && (
              <DataTable<Receipt>
                loading={false}
                rows={receipts}
                rowKey={(r) => r.id}
                emptyTitle="No receipts"
                emptyDescription="Receipts are issued when your payments are verified."
                columns={[
                  {
                    key: "number",
                    header: "Receipt",
                    render: (r) => (
                      <span className="font-mono font-medium text-slate-800">{r.number}</span>
                    ),
                  },
                  {
                    key: "invoice",
                    header: "Invoice",
                    render: (r) => (
                      <span className="font-mono text-slate-600">{r.invoice_number ?? "—"}</span>
                    ),
                  },
                  {
                    key: "amount",
                    header: "Amount",
                    render: (r) => (
                      <span className="font-semibold text-slate-900">{money(r.amount)}</span>
                    ),
                  },
                  {
                    key: "method",
                    header: "Method",
                    render: (r) => (
                      <span className="inline-flex items-center gap-1.5">
                        <span className="uppercase text-slate-600">{r.method ?? "—"}</span>
                        {String(r.method ?? "").toLowerCase() === "uddoktapay" && (
                          <span className="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700 ring-1 ring-inset ring-emerald-200">
                            Online
                          </span>
                        )}
                      </span>
                    ),
                  },
                  {
                    key: "trxid",
                    header: "TrxID",
                    render: (r) => (
                      <span className="font-mono text-slate-600">{r.trx_id ?? "—"}</span>
                    ),
                  },
                  {
                    key: "verified",
                    header: "Verified",
                    render: (r) => (
                      <span className="text-slate-500">
                        {r.verified_at ? formatDateInTz(r.verified_at) : "—"}
                      </span>
                    ),
                  },
                ]}
              />
            )}

            {tab === "history" && (
              <DataTable<SubHistory>
                loading={false}
                rows={data.subscription_history ?? []}
                rowKey={(r, i) => `${r.plan_name}-${r.starts_at ?? i}`}
                emptyTitle="No history"
                emptyDescription="Your past plans will appear here."
                columns={[
                  {
                    key: "plan",
                    header: "Plan",
                    render: (r) => (
                      <span className="font-medium text-slate-800">{r.plan_name}</span>
                    ),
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
                      <span className="text-slate-500">
                        {r.starts_at ? formatDateInTz(r.starts_at) : "—"}
                      </span>
                    ),
                  },
                  {
                    key: "ends",
                    header: "Ended",
                    render: (r) => (
                      <span className="text-slate-500">
                        {r.ends_at ? formatDateInTz(r.ends_at) : "—"}
                      </span>
                    ),
                  },
                ]}
              />
            )}
          </div>

          <PaidModal
            open={paidOpen}
            onClose={() => setPaidOpen(false)}
            invoices={invoices}
            onSubmitted={(msg) => {
              setNotice(msg);
              load();
            }}
          />
        </>
      )}
    </>
  );
}
