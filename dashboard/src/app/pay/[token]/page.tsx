"use client";

import { use, useCallback, useEffect, useState } from "react";
import { Wallet, Copy, Check } from "lucide-react";
import { Button } from "@/components/ui/Button";
import { Field, Input } from "@/components/ui/Field";

interface PayInfo {
  provider: string;
  provider_label: string;
  account_type?: string | null;
  account_number?: string | null;
  amount: number;
  currency: string;
  order_number?: string | null;
  status: string;
  expires_at?: string | null;
}

const STATUS_COPY: Record<string, { title: string; body: string }> = {
  pending: {
    title: "Complete your payment",
    body: "Send the amount below, then paste your TrxID so the store can verify it.",
  },
  verifying: {
    title: "Payment received",
    body: "Your TrxID is with the store — they'll confirm your order shortly.",
  },
  paid: {
    title: "Payment confirmed",
    body: "The store has confirmed your payment. Thank you!",
  },
  cancelled: {
    title: "Link cancelled",
    body: "This payment link is no longer active. Please contact the store.",
  },
  expired: {
    title: "Link expired",
    body: "This payment link has expired. Please ask the store for a new one.",
  },
};

export default function PayPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const [info, setInfo] = useState<PayInfo | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [trxId, setTrxId] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [copied, setCopied] = useState(false);

  const load = useCallback(async () => {
    setError(null);
    try {
      const res = await fetch(`/api/pay/${encodeURIComponent(token)}`);
      if (!res.ok) throw new Error("not_found");
      setInfo(await res.json());
    } catch {
      setError("This payment link is invalid or has been removed.");
    }
  }, [token]);

  useEffect(() => {
    load();
  }, [load]);

  const submit = async () => {
    setFormError(null);
    setSubmitting(true);
    try {
      const res = await fetch(`/api/pay/${encodeURIComponent(token)}/confirm`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ trx_id: trxId.trim() }),
      });
      const body = await res.json();
      if (!res.ok) {
        setFormError(body.message ?? "Could not submit the TrxID.");
        return;
      }
      await load();
      setTrxId("");
    } catch {
      setFormError("Network error. Please try again.");
    } finally {
      setSubmitting(false);
    }
  };

  const copyNumber = async () => {
    if (!info?.account_number) return;
    try {
      await navigator.clipboard.writeText(info.account_number);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1500);
    } catch {
      /* clipboard unavailable */
    }
  };

  return (
    <div className="flex min-h-screen items-center justify-center bg-slate-50 px-4 py-10">
      <div className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <div className="flex items-center gap-2">
          <Wallet className="h-5 w-5 text-brand-600" aria-hidden />
          <h1 className="text-lg font-semibold text-slate-900">Payment</h1>
        </div>

        {error ? (
          <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">
            {error}
          </p>
        ) : !info ? (
          <p className="mt-4 text-sm text-slate-500">Loading…</p>
        ) : (
          <div className="mt-4">
            <h2 className="text-base font-semibold text-slate-900">
              {(STATUS_COPY[info.status] ?? STATUS_COPY.pending).title}
            </h2>
            <p className="mt-1 text-sm text-slate-500">
              {(STATUS_COPY[info.status] ?? STATUS_COPY.pending).body}
            </p>

            {info.order_number && (
              <p className="mt-3 font-mono text-xs text-slate-500">
                Order {info.order_number}
              </p>
            )}

            <div className="mt-4 rounded-xl bg-slate-50 p-4">
              <p className="text-xs uppercase tracking-wider text-slate-500">
                Send via {info.provider_label}
                {info.account_type ? ` (${info.account_type})` : ""}
              </p>
              <div className="mt-1 flex items-center justify-between gap-3">
                <p className="font-mono text-2xl font-bold text-slate-900">
                  {info.account_number ?? "—"}
                </p>
                {info.account_number && (
                  <button
                    type="button"
                    onClick={copyNumber}
                    className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700"
                  >
                    {copied ? (
                      <Check className="h-3.5 w-3.5 text-green-600" aria-hidden />
                    ) : (
                      <Copy className="h-3.5 w-3.5" aria-hidden />
                    )}
                    {copied ? "Copied" : "Copy"}
                  </button>
                )}
              </div>
              <p className="mt-2 text-lg font-semibold text-slate-900">
                ৳{Number(info.amount).toLocaleString("en-US")} {info.currency}
              </p>
            </div>

            {info.status === "pending" && (
              <div className="mt-4">
                <Field
                  label="Your TrxID"
                  hint="Find it in your bKash/Nagad/Rocket transaction history."
                >
                  <Input
                    value={trxId}
                    onChange={(e) => setTrxId(e.target.value.toUpperCase())}
                    placeholder="e.g. 9HXK7P2M4Q"
                    className="font-mono uppercase"
                  />
                </Field>
                {formError && (
                  <p className="mt-2 rounded-lg bg-red-50 p-2.5 text-sm text-red-700" role="alert">
                    {formError}
                  </p>
                )}
                <Button
                  className="mt-3 w-full"
                  onClick={submit}
                  disabled={submitting || trxId.trim().length < 6}
                >
                  {submitting ? "Submitting…" : "I've paid — submit TrxID"}
                </Button>
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
