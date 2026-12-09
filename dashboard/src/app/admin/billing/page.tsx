"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  Banknote,
  CheckCircle2,
  Clock3,
  Landmark,
  Megaphone,
  Plus,
  RefreshCw,
  TimerOff,
  Wallet,
} from "lucide-react";
import {api, unwrap, friendlyError} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { unwrapKey } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select, Textarea } from "@/components/ui/Field";
import { Modal } from "@/components/ui/Modal";
import { Tabs } from "@/components/ui/Tabs";
import { StatCard } from "@/components/ui/StatCard";
import { Switch } from "@/components/ui/Switch";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { EmptyState } from "@/components/ui/EmptyState";
import { useToast } from "@/components/ui/Toast";
import { COMMON_TIMEZONES } from "@/lib/tz";
import { cn } from "@/lib/cn";

/* ------------------------------------------------------------------ types */

interface BillingOverview {
  mrr?: number | string | null;
  plan_distribution?: { plan_id: string; plan_name: string; count: number }[];
  trials_in_flight?: number;
  overdue_invoices?: {
    id: string;
    number: string;
    workspace_name: string;
    amount: number | string;
    days_overdue: number;
  }[];
  expiring_soon?: { workspace_name: string; plan_name: string; ends_at: string }[];
  revenue_12mo?: { month: string; total: number | string }[];
}

interface PaymentClaim {
  id: string;
  workspace?: { id: string; name: string } | null;
  invoice?: { id: string; number: string; amount: number | string } | null;
  method: string;
  trx_id: string;
  sender_msisdn?: string | null;
  amount: number | string;
  paid_at?: string | null;
  status: string;
  created_at?: string | null;
}

interface Invoice {
  id: string;
  number: string;
  workspace?: { id: string; name: string } | null;
  plan?: { name: string } | null;
  period_start?: string | null;
  period_end?: string | null;
  amount: number | string;
  currency?: string | null;
  status: string;
  due_at?: string | null;
  issued_at?: string | null;
  paid_at?: string | null;
}

interface AuditLog {
  id: string;
  workspace?: { id: string; name: string } | null;
  actor?: { id: string; name: string } | null;
  actor_type?: string | null;
  action: string;
  before?: unknown;
  after?: unknown;
  created_at?: string | null;
}

interface PaymentInstructions {
  bkash?: string;
  nagad?: string;
  rocket?: string;
  note?: string;
}

/** Platform settings for UddoktaPay (all optional — backend may not have deployed yet). */
interface AdminPlatformSettings {
  billing_payment_instructions?: PaymentInstructions;
  uddoktapay_enabled?: boolean;
  uddoktapay_sandbox?: boolean;
  uddoktapay_base_url?: string;
  uddoktapay_api_key_masked?: string | null;
  support_email?: string;
  platform_brand_name?: string;
  default_timezone?: string;
  announcement_enabled?: boolean;
  announcement_message?: string;
  token_lifetime_days?: number | string;
}

const UDDOKTAPAY_DEFAULT_BASE_URL = "https://sandbox.uddoktapay.com";

interface PlanLite {
  id: string;
  name: string;
  price_monthly: string | number;
}

interface WorkspaceLite {
  id: string;
  name: string;
}

interface PageMeta {
  current_page?: number;
  last_page?: number;
  total?: number;
}

/* ---------------------------------------------------------------- helpers */

function money(v: number | string | null | undefined): string {
  if (v === null || v === undefined || v === "") return "—";
  const n = Number(v);
  return Number.isNaN(n) ? "—" : `৳${n.toLocaleString("en-US")}`;
}

function claimRows(res: unknown): { rows: PaymentClaim[]; meta: PageMeta | null } {
  const r = res as Record<string, unknown> | null;
  const arr = Array.isArray(r)
    ? (r as PaymentClaim[])
    : ((r?.claims as PaymentClaim[] | undefined) ?? []);
  const meta = !Array.isArray(r) && r?.meta ? (r.meta as PageMeta) : null;
  return { rows: arr, meta };
}

function invoiceRows(res: unknown): { rows: Invoice[]; meta: PageMeta | null } {
  const r = res as Record<string, unknown> | null;
  const arr = Array.isArray(r)
    ? (r as Invoice[])
    : ((r?.invoices as Invoice[] | undefined) ?? []);
  const meta = !Array.isArray(r) && r?.meta ? (r.meta as PageMeta) : null;
  return { rows: arr, meta };
}

function auditRows(res: unknown): { rows: AuditLog[]; meta: PageMeta | null } {
  const r = res as Record<string, unknown> | null;
  const arr = Array.isArray(r)
    ? (r as AuditLog[])
    : ((r?.logs as AuditLog[] | undefined) ?? []);
  const meta = !Array.isArray(r) && r?.meta ? (r.meta as PageMeta) : null;
  return { rows: arr, meta };
}

const STATUS_STYLES: Record<string, string> = {
  draft: "bg-slate-100 text-slate-600 ring-slate-200",
  issued: "bg-sky-50 text-sky-700 ring-sky-200",
  paid: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  void: "bg-slate-100 text-slate-500 ring-slate-200",
  pending: "bg-amber-50 text-amber-700 ring-amber-200",
  verified: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  rejected: "bg-red-50 text-red-700 ring-red-200",
  past_due: "bg-red-50 text-red-700 ring-red-200",
  overdue: "bg-red-50 text-red-700 ring-red-200",
};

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

function MethodChip({ method }: { method: string | null | undefined }) {
  return (
    <span className="inline-flex items-center rounded-full bg-violet-50 px-2.5 py-0.5 text-xs font-medium uppercase text-violet-700 ring-1 ring-inset ring-violet-200">
      {method ?? "—"}
    </span>
  );
}

function Pager({ meta, onPage }: { meta: PageMeta | null; onPage: (p: number) => void }) {
  if (!meta || !meta.last_page || meta.last_page < 2) return null;
  const cur = meta.current_page ?? 1;
  return (
    <div className="mt-3 flex items-center justify-end gap-2 text-sm">
      <Button
        variant="secondary"
        disabled={cur <= 1}
        onClick={() => onPage(cur - 1)}
      >
        Previous
      </Button>
      <span className="text-slate-500">
        Page {cur} of {meta.last_page}
        {meta.total !== undefined ? ` (${meta.total})` : ""}
      </span>
      <Button
        variant="secondary"
        disabled={cur >= (meta.last_page ?? 1)}
        onClick={() => onPage(cur + 1)}
      >
        Next
      </Button>
    </div>
  );
}

function AuditDiff({ before, after }: { before: unknown; after: unknown }) {
  const text = JSON.stringify({ before, after }, null, 2);
  return (
    <details className="text-xs">
      <summary className="cursor-pointer text-brand-700 hover:underline">
        before → after
      </summary>
      <pre className="mt-1 max-h-40 overflow-auto rounded-lg bg-slate-50 p-2 text-slate-600">
        {text}
      </pre>
    </details>
  );
}

/* ------------------------------------------------------------ Overview tab */

function OverviewTab() {
  const toast = useToast();
  const [data, setData] = useState<BillingOverview | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [settings, setSettings] = useState<PaymentInstructions>({});
  const [settingsForm, setSettingsForm] = useState<PaymentInstructions>({});
  const [savingSettings, setSavingSettings] = useState(false);
  // Uddokta Pay online-payment settings (sandbox-first: off + sandbox mode by default)
  const [upay, setUpay] = useState({
    enabled: false,
    sandbox: true,
    base_url: UDDOKTAPAY_DEFAULT_BASE_URL,
  });
  const [upayKey, setUpayKey] = useState(""); // newly typed key — write-only, never rendered back
  const [upayKeyMasked, setUpayKeyMasked] = useState<string | null>(null);
  const [upayLoaded, setUpayLoaded] = useState(false);
  const [savingUpay, setSavingUpay] = useState(false);
  const [testingUpay, setTestingUpay] = useState(false);
  const [upayTest, setUpayTest] = useState<{ ok: boolean; text: string } | null>(null);
  // Platform-wide settings (brand, support, announcement banner, token lifetime)
  const [platform, setPlatform] = useState({
    support_email: "",
    platform_brand_name: "",
    default_timezone: "Asia/Dhaka",
    announcement_enabled: false,
    announcement_message: "",
    token_lifetime_days: "90",
  });
  const [savingPlatform, setSavingPlatform] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<BillingOverview>("/api/admin/billing/overview");
      setData(res ?? {});
    } catch (e) {
      setError(friendlyError(e));
      setData(null);
    } finally {
      setLoading(false);
    }
    try {
      const s = await api<{ settings?: AdminPlatformSettings }>("/api/admin/platform-settings");
      const st = s?.settings ?? {};
      const instr = st.billing_payment_instructions ?? {};
      setSettings(instr);
      setSettingsForm(instr);
      // Defensive: these keys may not exist until the backend ships the UddoktaPay work.
      setUpay({
        enabled: st.uddoktapay_enabled ?? false,
        sandbox: st.uddoktapay_sandbox ?? true,
        base_url: st.uddoktapay_base_url ?? UDDOKTAPAY_DEFAULT_BASE_URL,
      });
      setUpayKeyMasked(st.uddoktapay_api_key_masked ?? null);
      setUpayKey("");
      setPlatform({
        support_email: st.support_email ?? "",
        platform_brand_name: st.platform_brand_name ?? "",
        default_timezone: st.default_timezone ?? "Asia/Dhaka",
        announcement_enabled: st.announcement_enabled === true,
        announcement_message: st.announcement_message ?? "",
        token_lifetime_days: String(st.token_lifetime_days ?? 90),
      });
      setUpayLoaded(true);
    } catch {
      /* settings are optional */
      setUpayLoaded(true);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  /* Full PUT payload: every save persists all cards so none clobbers another. */
  const platformPayload = () => {
    const payload: Record<string, unknown> = {
      billing_payment_instructions: {
        bkash: settingsForm.bkash ?? "",
        nagad: settingsForm.nagad ?? "",
        rocket: settingsForm.rocket ?? "",
        note: settingsForm.note ?? "",
      },
      uddoktapay_enabled: upay.enabled,
      uddoktapay_sandbox: upay.sandbox,
      uddoktapay_base_url: upay.base_url.trim(),
      support_email: platform.support_email.trim(),
      platform_brand_name: platform.platform_brand_name.trim(),
      default_timezone: platform.default_timezone,
      announcement_enabled: platform.announcement_enabled,
      announcement_message: platform.announcement_message.trim(),
      token_lifetime_days: Math.max(1, parseInt(platform.token_lifetime_days || "90", 10) || 90),
    };
    // API key is write-only: send only when the admin typed a NEW value.
    if (upayKey.trim()) payload.uddoktapay_api_key = upayKey.trim();
    return payload;
  };

  const refreshFromSettings = (st: AdminPlatformSettings) => {
    const instr = st.billing_payment_instructions ?? settingsForm;
    setSettings(instr);
    setSettingsForm(instr);
    setUpay({
      enabled: st.uddoktapay_enabled ?? upay.enabled,
      sandbox: st.uddoktapay_sandbox ?? upay.sandbox,
      base_url: st.uddoktapay_base_url ?? upay.base_url,
    });
    setUpayKeyMasked(st.uddoktapay_api_key_masked ?? upayKeyMasked);
    setUpayKey("");
    setPlatform({
      support_email: st.support_email ?? platform.support_email,
      platform_brand_name: st.platform_brand_name ?? platform.platform_brand_name,
      default_timezone: st.default_timezone ?? platform.default_timezone,
      announcement_enabled: st.announcement_enabled ?? platform.announcement_enabled,
      announcement_message: st.announcement_message ?? platform.announcement_message,
      token_lifetime_days: String(st.token_lifetime_days ?? platform.token_lifetime_days),
    });
  };

  const saveSettings = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingSettings(true);
    try {
      const res = await api<{ settings?: AdminPlatformSettings }>("/api/admin/platform-settings", {
        method: "PUT",
        body: JSON.stringify(platformPayload()),
      });
      refreshFromSettings(res?.settings ?? {});
      toast.success("Payment instructions saved.");
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setSavingSettings(false);
    }
  };

  const saveUpay = async () => {
    setSavingUpay(true);
    try {
      const res = await api<{ settings?: AdminPlatformSettings }>("/api/admin/platform-settings", {
        method: "PUT",
        body: JSON.stringify(platformPayload()),
      });
      refreshFromSettings(res?.settings ?? {});
      toast.success("Uddokta Pay settings saved.");
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setSavingUpay(false);
    }
  };

  const savePlatform = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingPlatform(true);
    try {
      const res = await api<{ settings?: AdminPlatformSettings }>("/api/admin/platform-settings", {
        method: "PUT",
        body: JSON.stringify(platformPayload()),
      });
      refreshFromSettings(res?.settings ?? {});
      toast.success("Platform settings saved.");
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setSavingPlatform(false);
    }
  };

  const testUpay = async () => {
    setTestingUpay(true);
    setUpayTest(null);
    try {
      const res = await api<{ ok?: boolean; detail?: string; message?: string }>(
        "/api/admin/uddoktapay/test-connection",
        { method: "POST" }
      );
      if (res?.ok) {
        setUpayTest({
          ok: true,
          text: `Connection OK — ${res.detail ?? "UddoktaPay responded."}`,
        });
      } else {
        setUpayTest({ ok: false, text: res?.message ?? "Connection failed." });
      }
    } catch (e) {
      setUpayTest({ ok: false, text: friendlyError(e) });
    } finally {
      setTestingUpay(false);
    }
  };

  const dist = data?.plan_distribution ?? [];
  const overdue = data?.overdue_invoices ?? [];
  const expiring = data?.expiring_soon ?? [];
  const maxDist = Math.max(1, ...dist.map((d) => d.count ?? 0));
  const activeSubs = dist.reduce((a, d) => a + (d.count ?? 0), 0);
  const overdueTotal = overdue.reduce((a, i) => a + Number(i.amount ?? 0), 0);

  if (loading) return <LoadingPanel label="Loading billing overview…" />;
  if (error || !data)
    return <ErrorBanner message={error ?? "Could not load billing overview."} onRetry={load} />;

  return (
    <div className="space-y-6">
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="MRR" value={money(data.mrr)} icon={Banknote} hint="active subscriptions" />
        <StatCard
          label="Active subscriptions"
          value={String(activeSubs)}
          icon={CheckCircle2}
          hint={`${data.trials_in_flight ?? 0} trials in flight`}
        />
        <StatCard
          label="Trials in flight"
          value={String(data.trials_in_flight ?? 0)}
          icon={Clock3}
          hint="convert before expiry"
        />
        <StatCard
          label="Overdue"
          value={money(overdueTotal)}
          icon={AlertTriangle}
          deltaTone={overdue.length > 0 ? "down" : "flat"}
          delta={overdue.length > 0 ? `${overdue.length} invoices` : undefined}
          hint={overdue.length === 0 ? "nothing overdue" : undefined}
        />
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <div className="rounded-xl border border-slate-200 bg-white p-5">
          <h3 className="text-sm font-semibold text-slate-900">Plan distribution</h3>
          {dist.length === 0 ? (
            <p className="mt-2 text-sm text-slate-500">No subscriptions yet.</p>
          ) : (
            <div className="mt-3 space-y-3">
              {dist.map((d) => (
                <div key={d.plan_id}>
                  <div className="flex items-baseline justify-between text-sm">
                    <span className="font-medium text-slate-700">{d.plan_name}</span>
                    <span className="text-slate-500">{d.count}</span>
                  </div>
                  <div className="mt-1 h-2 overflow-hidden rounded-full bg-slate-100">
                    <div
                      className="h-full rounded-full bg-brand-600"
                      style={{ width: `${Math.max(4, ((d.count ?? 0) / maxDist) * 100)}%` }}
                    />
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>

        <div className="rounded-xl border border-slate-200 bg-white p-5">
          <h3 className="text-sm font-semibold text-slate-900">
            <Landmark className="mr-1.5 inline h-4 w-4 text-slate-400" aria-hidden />
            Payment instructions (shown to clients)
          </h3>
          <form onSubmit={saveSettings} className="mt-3 space-y-3">
            <div className="grid gap-3 sm:grid-cols-3">
              <Field label="bKash">
                <Input
                  value={settingsForm.bkash ?? ""}
                  onChange={(e) => setSettingsForm((f) => ({ ...f, bkash: e.target.value }))}
                  placeholder="01XXXXXXXXX"
                />
              </Field>
              <Field label="Nagad">
                <Input
                  value={settingsForm.nagad ?? ""}
                  onChange={(e) => setSettingsForm((f) => ({ ...f, nagad: e.target.value }))}
                  placeholder="01XXXXXXXXX"
                />
              </Field>
              <Field label="Rocket">
                <Input
                  value={settingsForm.rocket ?? ""}
                  onChange={(e) => setSettingsForm((f) => ({ ...f, rocket: e.target.value }))}
                  placeholder="01XXXXXXXXX"
                />
              </Field>
            </div>
            <Field label="Note" hint="e.g. Send money only — no cash-out charge">
              <Textarea
                value={settingsForm.note ?? ""}
                onChange={(e) => setSettingsForm((f) => ({ ...f, note: e.target.value }))}
                rows={2}
                placeholder="Payment note for clients…"
              />
            </Field>
            <div className="flex justify-end">
              <Button type="submit" loading={savingSettings}>
                Save instructions
              </Button>
            </div>
          </form>
          {(settings.bkash || settings.nagad || settings.rocket) && (
            <p className="mt-2 text-xs text-slate-400">
              Currently live: {[settings.bkash && `bKash ${settings.bkash}`, settings.nagad && `Nagad ${settings.nagad}`, settings.rocket && `Rocket ${settings.rocket}`].filter(Boolean).join(" · ")}
            </p>
          )}
        </div>

        <div className="rounded-xl border border-slate-200 bg-white p-5">
          <h3 className="text-sm font-semibold text-slate-900">
            <Wallet className="mr-1.5 inline h-4 w-4 text-slate-400" aria-hidden />
            Uddokta Pay (online payments)
          </h3>
          <p className="mt-1 text-sm text-slate-500">
            Let clients pay invoices online. Sandbox is on by default — switch to Production and
            add your live API key when ready.
          </p>
          {!upayLoaded ? (
            <p className="mt-3 text-sm text-slate-400">Loading settings…</p>
          ) : (
            <div className="mt-3 space-y-3">
              <div className="flex items-center justify-between gap-3 rounded-lg bg-slate-50 p-3">
                <div>
                  <p className="text-sm font-medium text-slate-800">Enable online payments</p>
                  <p className="text-xs text-slate-500">
                    Shows a “Pay online” button on client invoices.
                  </p>
                </div>
                <Switch
                  checked={upay.enabled}
                  onChange={(v) => setUpay((u) => ({ ...u, enabled: v }))}
                  label="Enable online payments"
                />
              </div>
              <div className="flex items-center justify-between gap-3">
                <span className="text-sm font-medium text-slate-700">Mode</span>
                <div className="flex rounded-lg bg-slate-100 p-1 text-sm">
                  {["sandbox", "production"].map((m) => {
                    const isSandbox = m === "sandbox";
                    const active = upay.sandbox === isSandbox;
                    return (
                      <button
                        key={m}
                        type="button"
                        onClick={() => setUpay((u) => ({ ...u, sandbox: isSandbox }))}
                        className={cn(
                          "rounded-md px-3 py-1.5 font-medium capitalize",
                          active
                            ? "bg-white text-slate-900 shadow-sm"
                            : "text-slate-500 hover:text-slate-700"
                        )}
                      >
                        {m}
                      </button>
                    );
                  })}
                </div>
              </div>
              <Field label="Base URL">
                <Input
                  value={upay.base_url}
                  onChange={(e) => setUpay((u) => ({ ...u, base_url: e.target.value }))}
                  placeholder={UDDOKTAPAY_DEFAULT_BASE_URL}
                  className="font-mono"
                />
              </Field>
              <Field
                label="API key"
                hint={
                  upayKeyMasked
                    ? `Saved: ${upayKeyMasked} — leave blank to keep it`
                    : "Not set — paste your UddoktaPay API key"
                }
              >
                <Input
                  type="password"
                  value={upayKey}
                  onChange={(e) => setUpayKey(e.target.value)}
                  placeholder={upayKeyMasked ? "••••••••" : "Paste API key…"}
                  autoComplete="new-password"
                />
              </Field>
              {upayTest && (
                <p
                  className={cn(
                    "text-sm",
                    upayTest.ok ? "text-emerald-600" : "text-red-600"
                  )}
                  role="status"
                >
                  {upayTest.text}
                </p>
              )}
              <div className="flex items-center justify-between gap-2 pt-1">
                <Button
                  type="button"
                  variant="secondary"
                  onClick={testUpay}
                  loading={testingUpay}
                  disabled={testingUpay}
                >
                  <RefreshCw className="h-4 w-4" aria-hidden />
                  Test connection
                </Button>
                <Button type="button" onClick={saveUpay} loading={savingUpay}>
                  Save Uddokta Pay
                </Button>
              </div>
            </div>
          )}
        </div>
      </div>

      <div className="rounded-xl border border-slate-200 bg-white p-5">
        <h3 className="text-sm font-semibold text-slate-900">
          <Megaphone className="mr-1.5 inline h-4 w-4 text-slate-400" aria-hidden />
          Platform
        </h3>
        <p className="mt-1 text-sm text-slate-500">
          Brand, support contact, and the banner shown to every dashboard user.
        </p>
        <form onSubmit={savePlatform} className="mt-3 space-y-3">
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Brand name" hint="Shown in emails and the dashboard header area.">
              <Input
                value={platform.platform_brand_name}
                onChange={(e) => setPlatform((p) => ({ ...p, platform_brand_name: e.target.value }))}
                placeholder="e.g. Thunder Bot"
              />
            </Field>
            <Field label="Support email" hint="Clients see this when they need help.">
              <Input
                type="email"
                value={platform.support_email}
                onChange={(e) => setPlatform((p) => ({ ...p, support_email: e.target.value }))}
                placeholder="support@example.com"
              />
            </Field>
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Default timezone" hint="Used for new workspaces.">
              <Select
                value={platform.default_timezone}
                onChange={(e) => setPlatform((p) => ({ ...p, default_timezone: e.target.value }))}
              >
                {COMMON_TIMEZONES.map((z) => (
                  <option key={z.value} value={z.value}>
                    {z.label}
                  </option>
                ))}
              </Select>
            </Field>
            <Field
              label="Login token lifetime (days)"
              hint="How long a sign-in session lasts before expiring."
            >
              <Input
                type="number"
                min={1}
                value={platform.token_lifetime_days}
                onChange={(e) => setPlatform((p) => ({ ...p, token_lifetime_days: e.target.value }))}
              />
            </Field>
          </div>
          <div className="flex items-center justify-between gap-3 rounded-lg bg-slate-50 p-3">
            <div>
              <p className="text-sm font-medium text-slate-800">Announcement banner</p>
              <p className="text-xs text-slate-500">
                Shows a dismissible banner at the top of every dashboard when enabled.
              </p>
            </div>
            <Switch
              checked={platform.announcement_enabled}
              onChange={(v) => setPlatform((p) => ({ ...p, announcement_enabled: v }))}
              label="Announcement banner"
            />
          </div>
          {platform.announcement_enabled && (
            <Field label="Announcement message">
              <Textarea
                value={platform.announcement_message}
                onChange={(e) => setPlatform((p) => ({ ...p, announcement_message: e.target.value }))}
                rows={2}
                placeholder="e.g. Scheduled maintenance this Friday 2–4am (Dhaka time)."
              />
            </Field>
          )}
          <div className="flex justify-end">
            <Button type="submit" loading={savingPlatform}>
              Save platform settings
            </Button>
          </div>
        </form>
      </div>

      <div className="rounded-xl border border-slate-200 bg-white p-5">
        <h3 className="text-sm font-semibold text-red-800">
          <AlertTriangle className="mr-1.5 inline h-4 w-4" aria-hidden />
          Overdue invoices ({overdue.length})
        </h3>
        {overdue.length === 0 ? (
          <p className="mt-2 text-sm text-slate-500">No overdue invoices. Good.</p>
        ) : (
          <div className="mt-3 overflow-x-auto">
            <table className="w-full min-w-[560px] text-sm">
              <thead>
                <tr className="text-left text-xs uppercase tracking-wide text-slate-400">
                  <th className="pb-2 pr-4">Workspace</th>
                  <th className="pb-2 pr-4">Invoice</th>
                  <th className="pb-2 pr-4 text-right">Amount</th>
                  <th className="pb-2 text-right">Days overdue</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {overdue.map((i) => (
                  <tr key={i.id}>
                    <td className="py-2 pr-4 font-medium text-slate-800">{i.workspace_name}</td>
                    <td className="py-2 pr-4 font-mono text-slate-600">{i.number}</td>
                    <td className="py-2 pr-4 text-right font-semibold text-red-700">{money(i.amount)}</td>
                    <td className="py-2 text-right text-slate-500">{i.days_overdue}d</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <div className="rounded-xl border border-slate-200 bg-white p-5">
        <h3 className="text-sm font-semibold text-slate-900">
          <TimerOff className="mr-1.5 inline h-4 w-4 text-slate-400" aria-hidden />
          Expiring within 7 days ({expiring.length})
        </h3>
        {expiring.length === 0 ? (
          <p className="mt-2 text-sm text-slate-500">Nothing expiring in the next 7 days.</p>
        ) : (
          <div className="mt-3 overflow-x-auto">
            <table className="w-full min-w-[560px] text-sm">
              <thead>
                <tr className="text-left text-xs uppercase tracking-wide text-slate-400">
                  <th className="pb-2 pr-4">Workspace</th>
                  <th className="pb-2 pr-4">Plan</th>
                  <th className="pb-2 text-right">Ends</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {expiring.map((e, i) => (
                  <tr key={`${e.workspace_name}-${e.ends_at}-${i}`}>
                    <td className="py-2 pr-4 font-medium text-slate-800">{e.workspace_name}</td>
                    <td className="py-2 pr-4 text-slate-600">{e.plan_name}</td>
                    <td className="py-2 text-right text-slate-500">{formatDateInTz(e.ends_at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}

/* ---------------------------------------------------------- Verify queue tab */

function ClaimsTab() {
  const [rows, setRows] = useState<PaymentClaim[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [verifying, setVerifying] = useState<PaymentClaim | null>(null);
  const [rejecting, setRejecting] = useState<PaymentClaim | null>(null);
  const [rejectReason, setRejectReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionMsg, setActionMsg] = useState<string | null>(null);

  const load = useCallback(
    async (p = 1) => {
      setLoading(true);
      setError(null);
      try {
        const res = await api<unknown>(`/api/admin/payment-claims?status=pending&page=${p}`);
        const { rows: list, meta: m } = claimRows(res);
        setRows(list);
        setMeta(m);
        setPage(p);
      } catch (e) {
        setError(friendlyError(e));
        setRows([]);
      } finally {
        setLoading(false);
      }
    },
    []
  );

  useEffect(() => {
    load(1);
  }, [load]);

  const doVerify = async () => {
    if (!verifying) return;
    setBusy(true);
    setActionError(null);
    setActionMsg(null);
    try {
      const res = await api<{ receipt?: { number?: string } }>(
        `/api/admin/payment-claims/${verifying.id}/verify`,
        { method: "POST" }
      );
      const receiptNo = res?.receipt?.number;
      setVerifying(null);
      setActionMsg(
        receiptNo
          ? `Payment verified — receipt ${receiptNo} issued and subscription activated.`
          : "Payment verified and subscription activated."
      );
      await load(1);
    } catch (e) {
      setActionError(friendlyError(e));
    } finally {
      setBusy(false);
    }
  };

  const doReject = async () => {
    if (!rejecting) return;
    if (!rejectReason.trim()) {
      setActionError("A rejection reason is required.");
      return;
    }
    setBusy(true);
    setActionError(null);
    setActionMsg(null);
    try {
      await api(`/api/admin/payment-claims/${rejecting.id}/reject`, {
        method: "POST",
        body: JSON.stringify({ reason: rejectReason.trim() }),
      });
      setRejecting(null);
      setRejectReason("");
      setActionMsg("Claim rejected. The client can submit a corrected TrxID.");
      await load(1);
    } catch (e) {
      setActionError(friendlyError(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <p className="text-sm text-slate-500">
          Clients who paid via bKash/Nagad/Rocket submit their TrxID here. Verify to activate
          their plan and issue a receipt.
        </p>
        <Button variant="secondary" onClick={() => load(page)} disabled={loading}>
          <RefreshCw className={cn("h-4 w-4", loading && "animate-spin")} aria-hidden />
          Refresh
        </Button>
      </div>

      {error && <ErrorBanner message={error} onRetry={() => load(1)} />}
      {actionError && <ErrorBanner message={actionError} />}
      {actionMsg && (
        <div
          className="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4"
          role="status"
        >
          <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" aria-hidden />
          <p className="text-sm text-emerald-800">{actionMsg}</p>
        </div>
      )}

      <DataTable<PaymentClaim>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        emptyTitle="No pending claims"
        emptyDescription="New payment claims from clients will appear here for verification."
        columns={[
          {
            key: "workspace",
            header: "Workspace",
            render: (r) => (
              <span className="font-medium text-slate-800">{r.workspace?.name ?? "—"}</span>
            ),
          },
          {
            key: "invoice",
            header: "Invoice",
            render: (r) => (
              <div className="flex flex-col">
                <span className="font-mono text-slate-700">{r.invoice?.number ?? "—"}</span>
                <span className="text-xs text-slate-500">{money(r.invoice?.amount)}</span>
              </div>
            ),
          },
          {
            key: "method",
            header: "Method",
            render: (r) => <MethodChip method={r.method} />,
          },
          {
            key: "trxid",
            header: "TrxID",
            render: (r) => <span className="font-mono text-slate-700">{r.trx_id}</span>,
          },
          {
            key: "sender",
            header: "Sender",
            render: (r) => <span className="font-mono text-slate-600">{r.sender_msisdn ?? "—"}</span>,
          },
          {
            key: "amount",
            header: "Paid",
            render: (r) => <span className="font-semibold text-slate-900">{money(r.amount)}</span>,
          },
          {
            key: "paid_at",
            header: "Paid at",
            render: (r) => (
              <span className="text-slate-500">{r.paid_at ? formatDateInTz(r.paid_at) : "—"}</span>
            ),
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-44",
            render: (r) => (
              <div className="flex items-center gap-2">
                <Button variant="secondary" onClick={() => { setActionError(null); setActionMsg(null); setVerifying(r); }}>
                  Verify
                </Button>
                <Button
                  variant="secondary"
                  onClick={() => { setActionError(null); setActionMsg(null); setRejectReason(""); setRejecting(r); }}
                >
                  Reject
                </Button>
              </div>
            ),
          },
        ]}
      />
      <Pager meta={meta} onPage={(p) => load(p)} />

      <Modal
        open={verifying !== null}
        onClose={() => setVerifying(null)}
        title="Verify payment"
        description={`Mark ${verifying?.trx_id} as verified? This activates the subscription and issues a receipt.`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setVerifying(null)}>
              Cancel
            </Button>
            <Button onClick={doVerify} loading={busy}>
              Verify & activate
            </Button>
          </>
        }
      >
        {verifying && (
          <dl className="space-y-2 text-sm">
            <div className="flex justify-between gap-4">
              <dt className="text-slate-500">Workspace</dt>
              <dd className="font-medium text-slate-800">{verifying.workspace?.name ?? "—"}</dd>
            </div>
            <div className="flex justify-between gap-4">
              <dt className="text-slate-500">Invoice</dt>
              <dd className="font-mono text-slate-700">{verifying.invoice?.number ?? "—"}</dd>
            </div>
            <div className="flex justify-between gap-4">
              <dt className="text-slate-500">Amount</dt>
              <dd className="font-semibold text-slate-900">
                {money(verifying.amount)}
                {verifying.invoice?.amount !== undefined &&
                  Number(verifying.amount) !== Number(verifying.invoice.amount) && (
                    <span className="ml-2 text-xs font-normal text-amber-700">
                      invoice is {money(verifying.invoice.amount)}
                    </span>
                  )}
              </dd>
            </div>
          </dl>
        )}
      </Modal>

      <Modal
        open={rejecting !== null}
        onClose={() => setRejecting(null)}
        title="Reject payment claim"
        description={`Reject ${rejecting?.trx_id}? The client will need to submit a corrected claim.`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setRejecting(null)}>
              Cancel
            </Button>
            <Button onClick={doReject} loading={busy} disabled={!rejectReason.trim()}>
              Reject claim
            </Button>
          </>
        }
      >
        <Field label="Reason" hint="Shown to the client, e.g. TrxID not found in bKash statement">
          <Textarea
            value={rejectReason}
            onChange={(e) => setRejectReason(e.target.value)}
            rows={3}
            placeholder="Reason for rejection…"
            autoFocus
          />
        </Field>
      </Modal>
    </div>
  );
}

/* ------------------------------------------------------------- Invoices tab */

const INVOICE_STATUSES = ["", "draft", "issued", "paid", "void", "past_due"] as const;

function InvoicesTab() {
  const [rows, setRows] = useState<Invoice[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [statusFilter, setStatusFilter] = useState<string>("");
  const [workspaceFilter, setWorkspaceFilter] = useState<string>("");
  const [workspaces, setWorkspaces] = useState<WorkspaceLite[]>([]);
  const [plans, setPlans] = useState<PlanLite[]>([]);

  // Issue-invoice modal
  const [issueOpen, setIssueOpen] = useState(false);
  const [form, setForm] = useState({
    workspace_id: "",
    plan_id: "",
    period_start: "",
    period_end: "",
    amount: "",
    due_in_days: "3",
  });
  const [issueError, setIssueError] = useState<string | null>(null);
  const [issuing, setIssuing] = useState(false);

  // Void modal
  const [voiding, setVoiding] = useState<Invoice | null>(null);
  const [voidReason, setVoidReason] = useState("");
  const [voidBusy, setVoidBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);

  const load = useCallback(async (p = 1, status = statusFilter, ws = workspaceFilter) => {
    setLoading(true);
    setError(null);
    try {
      const q = new URLSearchParams();
      if (status) q.set("status", status);
      if (ws) q.set("workspace_id", ws);
      q.set("page", String(p));
      const res = await api<unknown>(`/api/admin/invoices?${q.toString()}`);
      const { rows: list, meta: m } = invoiceRows(res);
      setRows(list);
      setMeta(m);
      setPage(p);
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, [statusFilter, workspaceFilter]);

  useEffect(() => {
    load(1, statusFilter, workspaceFilter);
  }, [load, statusFilter, workspaceFilter]);

  useEffect(() => {
    (async () => {
      try {
        const [wsRes, plansRes] = await Promise.all([
          api<unknown>("/api/admin/workspaces").catch(() => null),
          api<unknown>("/api/admin/plans").catch(() => null),
        ]);
        if (wsRes) setWorkspaces(unwrap<WorkspaceLite>(wsRes));
        if (plansRes) setPlans(unwrapKey<PlanLite>(plansRes, ["plans"]));
      } catch {
        /* optional */
      }
    })();
  }, []);

  const openIssue = () => {
    const today = new Date();
    const start = today.toISOString().slice(0, 10);
    const end = new Date(today.getTime() + 30 * 86400000).toISOString().slice(0, 10);
    setForm({ workspace_id: "", plan_id: "", period_start: start, period_end: end, amount: "", due_in_days: "3" });
    setIssueError(null);
    setIssueOpen(true);
  };

  const selectedPlan = plans.find((p) => p.id === form.plan_id);
  const effectiveAmount = form.amount.trim() || String(selectedPlan?.price_monthly ?? "");

  const doIssue = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.workspace_id || !form.plan_id) {
      setIssueError("Workspace and plan are required.");
      return;
    }
    setIssuing(true);
    setIssueError(null);
    try {
      const payload: Record<string, unknown> = {
        workspace_id: form.workspace_id,
        plan_id: form.plan_id,
        period_start: form.period_start || null,
        period_end: form.period_end || null,
        due_in_days: Number(form.due_in_days) || 3,
      };
      if (effectiveAmount.trim()) payload.amount = Number(effectiveAmount);
      await api("/api/admin/invoices", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      setIssueOpen(false);
      await load(1);
    } catch (err) {
      setIssueError(friendlyError(err));
    } finally {
      setIssuing(false);
    }
  };

  const doVoid = async () => {
    if (!voiding) return;
    if (!voidReason.trim()) {
      setActionError("A void reason is required.");
      return;
    }
    setVoidBusy(true);
    setActionError(null);
    try {
      await api(`/api/admin/invoices/${voiding.id}/void`, {
        method: "POST",
        body: JSON.stringify({ reason: voidReason.trim() }),
      });
      setVoiding(null);
      setVoidReason("");
      await load(page);
    } catch (e) {
      setActionError(friendlyError(e));
    } finally {
      setVoidBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <Field label="Status">
          <Select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)}>
            {INVOICE_STATUSES.map((s) => (
              <option key={s} value={s}>
                {s === "" ? "All statuses" : s.replace(/_/g, " ")}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Workspace">
          <Select value={workspaceFilter} onChange={(e) => setWorkspaceFilter(e.target.value)}>
            <option value="">All workspaces</option>
            {workspaces.map((w) => (
              <option key={w.id} value={w.id}>
                {w.name}
              </option>
            ))}
          </Select>
        </Field>
        <div className="ml-auto">
          <Button onClick={openIssue}>
            <Plus className="h-4 w-4" aria-hidden />
            Issue invoice
          </Button>
        </div>
      </div>

      {error && <ErrorBanner message={error} onRetry={() => load(1)} />}
      {actionError && <ErrorBanner message={actionError} />}

      <DataTable<Invoice>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        emptyTitle="No invoices"
        emptyDescription="Issue an invoice to bill a workspace for a plan period."
        columns={[
          {
            key: "number",
            header: "Invoice",
            render: (r) => <span className="font-mono font-medium text-slate-800">{r.number}</span>,
          },
          {
            key: "workspace",
            header: "Workspace",
            render: (r) => <span className="text-slate-700">{r.workspace?.name ?? "—"}</span>,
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
            render: (r) => <span className="font-semibold text-slate-900">{money(r.amount)}</span>,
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
              <span className="text-slate-500">{r.due_at ? formatDateInTz(r.due_at) : "—"}</span>
            ),
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-20",
            render: (r) =>
              r.status?.toLowerCase() === "issued" ? (
                <Button
                  variant="secondary"
                  onClick={() => { setActionError(null); setVoidReason(""); setVoiding(r); }}
                >
                  Void
                </Button>
              ) : null,
          },
        ]}
      />
      <Pager meta={meta} onPage={(p) => load(p)} />

      <Modal
        open={issueOpen}
        onClose={() => setIssueOpen(false)}
        title="Issue invoice"
        description="Create a numbered invoice for a workspace and plan period."
      >
        <form onSubmit={doIssue} className="space-y-4">
          <Field label="Workspace">
            <Select
              value={form.workspace_id}
              onChange={(e) => setForm((f) => ({ ...f, workspace_id: e.target.value }))}
              required
            >
              <option value="">Select workspace…</option>
              {workspaces.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Plan">
            <Select
              value={form.plan_id}
              onChange={(e) => setForm((f) => ({ ...f, plan_id: e.target.value }))}
              required
            >
              <option value="">Select plan…</option>
              {plans.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.name} — ৳{Number(p.price_monthly).toLocaleString()}/mo
                </option>
              ))}
            </Select>
          </Field>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Period start">
              <Input
                type="date"
                value={form.period_start}
                onChange={(e) => setForm((f) => ({ ...f, period_start: e.target.value }))}
              />
            </Field>
            <Field label="Period end">
              <Input
                type="date"
                value={form.period_end}
                onChange={(e) => setForm((f) => ({ ...f, period_end: e.target.value }))}
              />
            </Field>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field
              label="Amount (৳)"
              hint={selectedPlan ? `Plan price: ৳${Number(selectedPlan.price_monthly).toLocaleString()}` : undefined}
            >
              <Input
                type="number"
                min="0"
                step="0.01"
                value={form.amount}
                onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
                placeholder={effectiveAmount || "Plan price"}
              />
            </Field>
            <Field label="Due in (days)">
              <Input
                type="number"
                min="0"
                value={form.due_in_days}
                onChange={(e) => setForm((f) => ({ ...f, due_in_days: e.target.value }))}
              />
            </Field>
          </div>
          {issueError && (
            <p className="text-sm text-red-600" role="alert">
              {issueError}
            </p>
          )}
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={() => setIssueOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" loading={issuing}>
              Issue invoice
            </Button>
          </div>
        </form>
      </Modal>

      <Modal
        open={voiding !== null}
        onClose={() => setVoiding(null)}
        title="Void invoice"
        description={`Void ${voiding?.number}? This cannot be undone.`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setVoiding(null)}>
              Cancel
            </Button>
            <Button onClick={doVoid} loading={voidBusy} disabled={!voidReason.trim()}>
              Void invoice
            </Button>
          </>
        }
      >
        <Field label="Reason">
          <Textarea
            value={voidReason}
            onChange={(e) => setVoidReason(e.target.value)}
            rows={2}
            placeholder="Why is this invoice being voided? e.g. issued twice"
            autoFocus
          />
        </Field>
      </Modal>
    </div>
  );
}

/* ------------------------------------------------------------- Audit log tab */

const AUDIT_ACTIONS = [
  "",
  "plan_changed",
  "subscription_created",
  "subscription_cancelled",
  "subscription_expired",
  "payment_verified",
  "payment_rejected",
  "invoice_issued",
  "invoice_voided",
  "comp_granted",
] as const;

function AuditTab() {
  const [rows, setRows] = useState<AuditLog[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [actionFilter, setActionFilter] = useState<string>("");
  const [workspaceFilter, setWorkspaceFilter] = useState<string>("");
  const [workspaces, setWorkspaces] = useState<WorkspaceLite[]>([]);

  const load = useCallback(async (p = 1, action = actionFilter, ws = workspaceFilter) => {
    setLoading(true);
    setError(null);
    try {
      const q = new URLSearchParams();
      if (action) q.set("action", action);
      if (ws) q.set("workspace_id", ws);
      q.set("page", String(p));
      const res = await api<unknown>(`/api/admin/billing/audit?${q.toString()}`);
      const { rows: list, meta: m } = auditRows(res);
      setRows(list);
      setMeta(m);
      setPage(p);
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, [actionFilter, workspaceFilter]);

  useEffect(() => {
    load(1, actionFilter, workspaceFilter);
  }, [load, actionFilter, workspaceFilter]);

  useEffect(() => {
    api<unknown>("/api/admin/workspaces")
      .then((res) => setWorkspaces(unwrap<WorkspaceLite>(res)))
      .catch(() => {});
  }, []);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <Field label="Action">
          <Select value={actionFilter} onChange={(e) => setActionFilter(e.target.value)}>
            {AUDIT_ACTIONS.map((a) => (
              <option key={a} value={a}>
                {a === "" ? "All actions" : a.replace(/_/g, " ")}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Workspace">
          <Select value={workspaceFilter} onChange={(e) => setWorkspaceFilter(e.target.value)}>
            <option value="">All workspaces</option>
            {workspaces.map((w) => (
              <option key={w.id} value={w.id}>
                {w.name}
              </option>
            ))}
          </Select>
        </Field>
      </div>

      {error && <ErrorBanner message={error} onRetry={() => load(1)} />}

      <DataTable<AuditLog>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        emptyTitle="No audit entries"
        emptyDescription="Billing actions (plan changes, payment verifications, cancellations) will be logged here."
        columns={[
          {
            key: "time",
            header: "Time",
            render: (r) => (
              <span className="whitespace-nowrap text-slate-500">
                {r.created_at ? formatDateInTz(r.created_at) : "—"}
              </span>
            ),
          },
          {
            key: "actor",
            header: "Actor",
            render: (r) => (
              <span className="text-slate-700">
                {r.actor?.name ?? (r.actor_type ? `system (${r.actor_type})` : "system")}
              </span>
            ),
          },
          {
            key: "workspace",
            header: "Workspace",
            render: (r) => <span className="text-slate-700">{r.workspace?.name ?? "—"}</span>,
          },
          {
            key: "action",
            header: "Action",
            render: (r) => (
              <span className="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700 ring-1 ring-inset ring-slate-200">
                {r.action.replace(/_/g, " ")}
              </span>
            ),
          },
          {
            key: "diff",
            header: "Change",
            render: (r) => <AuditDiff before={r.before} after={r.after} />,
          },
        ]}
      />
      <Pager meta={meta} onPage={(p) => load(p)} />
    </div>
  );
}

/* ------------------------------------------------------------------ page */

const BILLING_TABS = [
  { id: "overview", label: "Overview" },
  { id: "claims", label: "Verify queue" },
  { id: "invoices", label: "Invoices" },
  { id: "audit", label: "Audit log" },
];

export default function AdminBillingPage() {
  const [tab, setTab] = useState("overview");
  const active = useMemo(() => BILLING_TABS.find((t) => t.id === tab) ?? BILLING_TABS[0], [tab]);

  return (
    <>
      <PageHeader
        title="Billing"
        description="MRR, invoices, payment verification, and the billing audit trail."
      />
      <Tabs tabs={BILLING_TABS} active={active.id} onChange={setTab} />
      <div className="mt-6">
        {active.id === "overview" && <OverviewTab />}
        {active.id === "claims" && <ClaimsTab />}
        {active.id === "invoices" && <InvoicesTab />}
        {active.id === "audit" && <AuditTab />}
      </div>
    </>
  );
}
