"use client";

import { useCallback, useEffect, useState } from "react";
import { ShoppingCart, Bell } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { Badge } from "@/components/ui/Badge";
import { Tabs } from "@/components/ui/Tabs";
import { Field, Textarea } from "@/components/ui/Field";
import { Switch } from "@/components/ui/Switch";

interface CartItem {
  id: string;
  name: string;
  price?: number | null;
}

interface Cart {
  id: string;
  items: CartItem[];
  item_names: string;
  customer_name?: string | null;
  customer_phone?: string | null;
  status: string;
  reminders_sent: number;
  last_activity_at?: string | null;
  abandoned_at?: string | null;
  recovered_at?: string | null;
}

interface Stats {
  abandoned: number;
  recovered: number;
  ordered: number;
  recovery_rate: number;
}

const STATUS_TONE: Record<string, "info" | "warning" | "success" | "neutral"> = {
  active: "info",
  abandoned: "warning",
  recovered: "success",
  ordered: "neutral",
};

const TABS = [
  { id: "all", label: "All" },
  { id: "abandoned", label: "Abandoned" },
  { id: "recovered", label: "Recovered" },
  { id: "active", label: "Active" },
];

export default function ClientCartsPage() {
  const [rows, setRows] = useState<Cart[]>([]);
  const [stats, setStats] = useState<Stats | null>(null);
  const [status, setStatus] = useState("all");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [reminding, setReminding] = useState<string | null>(null);
  const [enabled, setEnabled] = useState(true);
  const [message, setMessage] = useState("");
  const [savingSettings, setSavingSettings] = useState(false);
  const [settingsSaved, setSettingsSaved] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const q = status === "all" ? "" : `?status=${encodeURIComponent(status)}`;
      const [cRes, sRes] = await Promise.all([
        api<{ data: Cart[]; stats: Stats }>(`/api/client/carts${q}`),
        api<{ settings: { cart_recovery_enabled: boolean; cart_recovery_message?: string | null } }>(
          "/api/client/settings"
        ),
      ]);
      setRows(cRes.data);
      setStats(cRes.stats);
      setEnabled(sRes.settings.cart_recovery_enabled !== false);
      setMessage(String(sRes.settings.cart_recovery_message ?? ""));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, [status]);

  useEffect(() => {
    load();
  }, [load]);

  const remind = async (id: string) => {
    setReminding(id);
    try {
      await api(`/api/client/carts/${id}/remind`, { method: "POST" });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setReminding(null);
    }
  };

  const saveSettings = async () => {
    setSavingSettings(true);
    setSettingsSaved(false);
    try {
      await api("/api/client/settings", {
        method: "PUT",
        body: JSON.stringify({
          cart_recovery_enabled: enabled,
          cart_recovery_message: message.trim() || null,
        }),
      });
      setSettingsSaved(true);
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setSavingSettings(false);
    }
  };

  return (
    <>
      <PageHeader
        title="Carts"
        description="Shoppers who looked at products but didn't order — win them back automatically."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {stats && (
        <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
          {[
            { label: "Abandoned", value: stats.abandoned },
            { label: "Recovered", value: stats.recovered },
            { label: "Ordered", value: stats.ordered },
            { label: "Recovery rate", value: `${stats.recovery_rate}%` },
          ].map((s) => (
            <div key={s.label} className="rounded-xl border border-slate-200 bg-white p-4">
              <p className="text-xs font-medium uppercase tracking-wider text-slate-500">
                {s.label}
              </p>
              <p className="mt-1 text-2xl font-bold text-slate-900">{s.value}</p>
            </div>
          ))}
        </div>
      )}

      <div className="mb-6 rounded-xl border border-slate-200 bg-white p-5">
        <div className="flex items-center justify-between gap-4">
          <div>
            <h2 className="text-sm font-semibold text-slate-900">Automatic recovery</h2>
            <p className="mt-0.5 text-sm text-slate-500">
              After 60 idle minutes the bot sends a reminder (max 2), inside
              Meta&apos;s 24-hour window.
            </p>
          </div>
          <Switch checked={enabled} onChange={setEnabled} label="Automatic recovery" />
        </div>
        <div className="mt-4">
          <Field
            label="Reminder message"
            hint="Use {items} for the product names. Leave empty for the default."
          >
            <Textarea
              value={message}
              onChange={(e) => setMessage(e.target.value)}
              placeholder="Hi! Still thinking about {items}? Reply here and I'll help you complete your order."
              rows={2}
            />
          </Field>
        </div>
        <div className="mt-3 flex items-center gap-3">
          <Button size="sm" onClick={saveSettings} disabled={savingSettings}>
            {savingSettings ? "Saving…" : "Save settings"}
          </Button>
          {settingsSaved && (
            <p className="text-xs text-green-700">Saved.</p>
          )}
        </div>
      </div>

      <div className="mb-4">
        <Tabs tabs={TABS} active={status} onChange={setStatus} />
      </div>

      {loading ? (
        <LoadingPanel label="Loading carts…" />
      ) : rows.length === 0 ? (
        <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center">
          <ShoppingCart className="mx-auto h-8 w-8 text-slate-300" aria-hidden />
          <p className="mt-2 text-sm font-medium text-slate-900">No carts here</p>
          <p className="mt-1 text-sm text-slate-500">
            When shoppers view products in chat, their carts appear here.
          </p>
        </div>
      ) : (
        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b border-slate-100 text-left text-xs uppercase tracking-wider text-slate-500">
                <th className="px-4 py-3 font-medium">Items</th>
                <th className="px-4 py-3 font-medium">Customer</th>
                <th className="px-4 py-3 font-medium">Status</th>
                <th className="px-4 py-3 font-medium">Reminders</th>
                <th className="px-4 py-3 font-medium text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {rows.map((r) => (
                <tr key={r.id}>
                  <td className="px-4 py-3">
                    <p className="font-medium text-slate-900">
                      {r.item_names || "—"}
                    </p>
                    <p className="text-xs text-slate-500">
                      {r.items.length} item{r.items.length === 1 ? "" : "s"}
                    </p>
                  </td>
                  <td className="px-4 py-3">
                    <p className="text-slate-900">{r.customer_name || "—"}</p>
                    <p className="font-mono text-xs text-slate-500">{r.customer_phone || ""}</p>
                  </td>
                  <td className="px-4 py-3">
                    <Badge tone={STATUS_TONE[r.status] ?? "neutral"}>{r.status}</Badge>
                  </td>
                  <td className="px-4 py-3 text-slate-600">{r.reminders_sent}/2</td>
                  <td className="px-4 py-3 text-right">
                    {r.status === "abandoned" && (
                      <button
                        type="button"
                        disabled={reminding === r.id}
                        onClick={() => remind(r.id)}
                        className="inline-flex items-center gap-1 text-xs font-medium text-brand-700 hover:text-brand-800 disabled:opacity-50"
                      >
                        <Bell className="h-3.5 w-3.5" aria-hidden />
                        {reminding === r.id ? "Sending…" : "Remind now"}
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
