"use client";

import { useCallback, useEffect, useState } from "react";
import { Wallet, Copy, Check } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { Badge } from "@/components/ui/Badge";
import { Field, Input, Select } from "@/components/ui/Field";
import { Modal, ConfirmDialog } from "@/components/ui/Modal";
import { useToast } from "@/components/ui/Toast";
import { cn } from "@/lib/cn";

interface PaymentMethod {
  id: string;
  provider: string;
  account_type: string;
  account_number: string;
  label?: string | null;
  is_active: boolean;
  is_default: boolean;
}

interface PaymentRequest {
  id: string;
  order_number?: string | null;
  provider_label: string;
  amount: number;
  status: string;
  trx_id?: string | null;
  pay_url: string;
  account_number?: string | null;
  created_at?: string;
}

const PROVIDERS = [
  { id: "bkash", label: "bKash" },
  { id: "nagad", label: "Nagad" },
  { id: "rocket", label: "Rocket" },
];

const STATUS_TONE: Record<string, "info" | "warning" | "success" | "neutral" | "danger"> = {
  pending: "warning",
  verifying: "info",
  paid: "success",
  cancelled: "neutral",
  expired: "danger",
};

export default function ClientPaymentsPage() {
  const toast = useToast();
  const [methods, setMethods] = useState<PaymentMethod[]>([]);
  const [requests, setRequests] = useState<PaymentRequest[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [dialog, setDialog] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [deletingId, setDeletingId] = useState<string | null>(null);
  const [deletingBusy, setDeletingBusy] = useState(false);
  const [provider, setProvider] = useState("bkash");
  const [accountType, setAccountType] = useState("personal");
  const [accountNumber, setAccountNumber] = useState("");
  const [label, setLabel] = useState("");
  const [acting, setActing] = useState<string | null>(null);
  const [copied, setCopied] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [mRes, rRes] = await Promise.all([
        api<{ methods: PaymentMethod[] }>("/api/client/payment-methods"),
        api<{ data: PaymentRequest[] }>("/api/client/payment-requests"),
      ]);
      setMethods(mRes.methods);
      setRequests(rRes.data);
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const resetForm = () => {
    setProvider("bkash");
    setAccountType("personal");
    setAccountNumber("");
    setLabel("");
    setFormError(null);
  };

  const saveMethod = async () => {
    setFormError(null);
    setSaving(true);
    try {
      await api("/api/client/payment-methods", {
        method: "POST",
        body: JSON.stringify({
          provider,
          account_type: accountType,
          account_number: accountNumber.trim(),
          label: label.trim() || undefined,
          is_default: methods.length === 0,
        }),
      });
      setDialog(false);
      resetForm();
      await load();
    } catch (e) {
      setFormError(friendlyError(e));
    } finally {
      setSaving(false);
    }
  };

  const deleteMethod = async () => {
    if (!deletingId) return;
    setDeletingBusy(true);
    try {
      await api(`/api/client/payment-methods/${deletingId}`, { method: "DELETE" });
      setDeletingId(null);
      toast.success("Payment number removed.");
      await load();
    } catch (e) {
      setError(friendlyError(e));
      setDeletingId(null);
    } finally {
      setDeletingBusy(false);
    }
  };

  const act = async (id: string, action: "verify" | "cancel") => {
    setActing(id);
    try {
      await api(`/api/client/payment-requests/${id}/${action}`, { method: "POST" });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setActing(null);
    }
  };

  const copy = async (text: string, id: string) => {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(id);
      window.setTimeout(() => setCopied(null), 1500);
    } catch {
      /* clipboard unavailable */
    }
  };

  return (
    <>
      <PageHeader
        title="Payments"
        description="Collect bKash / Nagad / Rocket advance payments to cut COD returns."
        actions={
          <Button size="sm" onClick={() => { resetForm(); setDialog(true); }}>
            Add number
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading payments…" />
      ) : (
        <div className="grid gap-6">
          <section>
            <h2 className="mb-3 text-sm font-semibold text-slate-900">Receive numbers</h2>
            {methods.length === 0 ? (
              <div className="rounded-xl border border-dashed border-slate-300 bg-white p-6 text-sm text-slate-500">
                No payment numbers yet. Add your bKash, Nagad or Rocket number —
                the bot will use it when customers agree to pay an advance.
              </div>
            ) : (
              <div className="grid gap-3 md:grid-cols-3">
                {methods.map((m) => (
                  <div key={m.id} className="rounded-xl border border-slate-200 bg-white p-4">
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-2">
                        <Wallet className="h-4 w-4 text-slate-400" aria-hidden />
                        <span className="text-sm font-semibold text-slate-900">
                          {PROVIDERS.find((p) => p.id === m.provider)?.label ?? m.provider}
                        </span>
                      </div>
                      <div className="flex gap-1.5">
                        {m.is_default && <Badge tone="brand">default</Badge>}
                        {!m.is_active && <Badge tone="neutral">off</Badge>}
                      </div>
                    </div>
                    <p className="mt-2 font-mono text-lg font-semibold text-slate-900">
                      {m.account_number}
                    </p>
                    <p className="text-xs text-slate-500">
                      {m.account_type === "merchant" ? "Merchant" : "Personal"}
                      {m.label ? ` · ${m.label}` : ""}
                    </p>
                    <button
                      type="button"
                      onClick={() => setDeletingId(m.id)}
                      className="mt-3 text-xs font-medium text-red-600 hover:text-red-700"
                    >
                      Remove
                    </button>
                  </div>
                ))}
              </div>
            )}
          </section>

          <section>
            <h2 className="mb-3 text-sm font-semibold text-slate-900">Payment requests</h2>
            {requests.length === 0 ? (
              <div className="rounded-xl border border-dashed border-slate-300 bg-white p-6 text-sm text-slate-500">
                No payment requests yet. Create one from an order, or let the AI
                offer an advance in chat.
              </div>
            ) : (
              <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-left text-xs uppercase tracking-wider text-slate-500">
                      <th className="px-4 py-3 font-medium">Order</th>
                      <th className="px-4 py-3 font-medium">Via</th>
                      <th className="px-4 py-3 font-medium">Amount</th>
                      <th className="px-4 py-3 font-medium">TrxID</th>
                      <th className="px-4 py-3 font-medium">Status</th>
                      <th className="px-4 py-3 font-medium text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {requests.map((r) => (
                      <tr key={r.id}>
                        <td className="px-4 py-3 font-mono text-xs">
                          {r.order_number ?? "—"}
                        </td>
                        <td className="px-4 py-3 text-slate-600">{r.provider_label}</td>
                        <td className="px-4 py-3 font-semibold text-slate-900">
                          ৳{Number(r.amount).toLocaleString("en-US")}
                        </td>
                        <td className="px-4 py-3 font-mono text-xs text-slate-600">
                          {r.trx_id ?? "—"}
                        </td>
                        <td className="px-4 py-3">
                          <Badge tone={STATUS_TONE[r.status] ?? "neutral"}>{r.status}</Badge>
                        </td>
                        <td className="px-4 py-3">
                          <div className="flex justify-end gap-2">
                            <button
                              type="button"
                              onClick={() => copy(r.pay_url, r.id)}
                              className="inline-flex items-center gap-1 text-xs font-medium text-slate-600 hover:text-slate-900"
                              title="Copy pay link"
                            >
                              {copied === r.id ? (
                                <Check className="h-3.5 w-3.5 text-green-600" aria-hidden />
                              ) : (
                                <Copy className="h-3.5 w-3.5" aria-hidden />
                              )}
                              Link
                            </button>
                            {(r.status === "pending" || r.status === "verifying") && (
                              <>
                                <button
                                  type="button"
                                  disabled={acting === r.id}
                                  onClick={() => act(r.id, "verify")}
                                  className="text-xs font-medium text-green-700 hover:text-green-800 disabled:opacity-50"
                                >
                                  Verify paid
                                </button>
                                <button
                                  type="button"
                                  disabled={acting === r.id}
                                  onClick={() => act(r.id, "cancel")}
                                  className="text-xs font-medium text-red-600 hover:text-red-700 disabled:opacity-50"
                                >
                                  Cancel
                                </button>
                              </>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </div>
      )}

      <Modal open={dialog} onClose={() => setDialog(false)} title="Add payment number">
        <div className="grid gap-4">
          {formError && (
            <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">
              {formError}
            </p>
          )}
          <Field label="Provider">
            <Select value={provider} onChange={(e) => setProvider(e.target.value)}>
              {PROVIDERS.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.label}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Account type" hint="Personal numbers are the BD standard for small sellers.">
            <Select value={accountType} onChange={(e) => setAccountType(e.target.value)}>
              <option value="personal">Personal</option>
              <option value="merchant">Merchant</option>
            </Select>
          </Field>
          <Field label="Account number" hint="11-digit mobile number, e.g. 01712345678.">
            <Input
              value={accountNumber}
              onChange={(e) => setAccountNumber(e.target.value)}
              placeholder="01712345678"
              inputMode="numeric"
            />
          </Field>
          <Field label="Label (optional)">
            <Input
              value={label}
              onChange={(e) => setLabel(e.target.value)}
              placeholder="e.g. Main bKash"
            />
          </Field>
          <div className={cn("flex justify-end gap-2")}>
            <Button variant="secondary" onClick={() => setDialog(false)}>
              Cancel
            </Button>
            <Button onClick={saveMethod} disabled={saving || accountNumber.trim().length < 11}>
              {saving ? "Saving…" : "Save"}
            </Button>
          </div>
        </div>
      </Modal>

      <ConfirmDialog
        open={deletingId !== null}
        onClose={() => setDeletingId(null)}
        onConfirm={deleteMethod}
        title="Remove payment number?"
        message="Customers will no longer be offered this number for manual payments."
        confirmLabel="Remove"
        danger
        loading={deletingBusy}
      />
    </>
  );
}
