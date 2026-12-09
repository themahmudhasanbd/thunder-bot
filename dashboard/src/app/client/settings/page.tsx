"use client";

import { useCallback, useEffect, useState } from "react";
import { api, friendlyError } from "@/lib/api";
import { pageDisplayName, unwrapKey, type ClientSettings, type PageConnection } from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select, Textarea } from "@/components/ui/Field";
import { Switch } from "@/components/ui/Switch";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { COMMON_TIMEZONES, setStoredTz } from "@/lib/tz";

const DAYS = [
  { key: "sat", label: "Saturday" },
  { key: "sun", label: "Sunday" },
  { key: "mon", label: "Monday" },
  { key: "tue", label: "Tuesday" },
  { key: "wed", label: "Wednesday" },
  { key: "thu", label: "Thursday" },
  { key: "fri", label: "Friday" },
] as const;

type DayHours = { open: string; close: string };

function parseBusinessHours(raw: string): Record<string, DayHours> {
  if (!raw.trim()) return {};
  try {
    const parsed = JSON.parse(raw) as Record<string, unknown>;
    const out: Record<string, DayHours> = {};
    for (const d of DAYS) {
      const v = parsed[d.key];
      if (v && typeof v === "object") {
        const o = v as Record<string, unknown>;
        if (typeof o.open === "string" && typeof o.close === "string") {
          out[d.key] = { open: o.open, close: o.close };
        }
      }
    }
    return out;
  } catch {
    return {};
  }
}

const str = (v: unknown, fallback = ""): string =>
  v === null || v === undefined ? fallback : String(v);
const numStr = (v: unknown, fallback: string): string => {
  if (v === null || v === undefined || v === "") return fallback;
  const n = Number(v);
  return Number.isFinite(n) ? String(n) : fallback;
};
const bool = (v: unknown, fallback: boolean): boolean =>
  typeof v === "boolean" ? v : fallback;

export default function ClientSettingsPage() {
  const toast = useToast();
  // Existing fields
  const [businessName, setBusinessName] = useState("");
  const [tgToken, setTgToken] = useState("");
  const [tgTokenSet, setTgTokenSet] = useState(false);
  const [tgChatId, setTgChatId] = useState("");
  const [tgOrders, setTgOrders] = useState(true);
  const [tgAiFailures, setTgAiFailures] = useState(true);
  const [tgTesting, setTgTesting] = useState(false);
  const [tgTestMsg, setTgTestMsg] = useState<string | null>(null);
  const [replyDelay, setReplyDelay] = useState("0");
  const [humanPause, setHumanPause] = useState("30");
  const [bpPhone, setBpPhone] = useState("");
  const [bpAddress, setBpAddress] = useState("");
  const [bpWebsite, setBpWebsite] = useState("");
  const [bpDelivery, setBpDelivery] = useState("");
  const [bpPayments, setBpPayments] = useState("");
  const [cmEnabled, setCmEnabled] = useState(false);
  const [cmKeywords, setCmKeywords] = useState("price,pp,দাম");
  const [cmMessage, setCmMessage] = useState("");
  const [cmHide, setCmHide] = useState(false);
  const [adRefMap, setAdRefMap] = useState("");
  const [pages, setPages] = useState<PageConnection[]>([]);
  // (a) Bot messages
  const [welcomeMessage, setWelcomeMessage] = useState("");
  const [fallbackMessage, setFallbackMessage] = useState("");
  // (b) AI tuning
  const [aiTemp, setAiTemp] = useState("0.7");
  const [aiMaxTokens, setAiMaxTokens] = useState("1000");
  const [visionTemp, setVisionTemp] = useState("0.7");
  const [visionMaxTokens, setVisionMaxTokens] = useState("1000");
  // (c) Business hours
  const [timezone, setTimezone] = useState("Asia/Dhaka");
  const [dayHours, setDayHours] = useState<Record<string, DayHours>>({});
  const [offHoursMode, setOffHoursMode] = useState("disabled");
  const [awayMessage, setAwayMessage] = useState("");
  const [holidayMode, setHolidayMode] = useState(false);
  const [holidayMessage, setHolidayMessage] = useState("");
  // (d) Notifications
  const [handoffEmail, setHandoffEmail] = useState("");
  const [handoffTelegram, setHandoffTelegram] = useState(true);
  const [notifyNewOrder, setNotifyNewOrder] = useState(true);
  const [notifyPaymentRequest, setNotifyPaymentRequest] = useState(true);
  const [notifySubWarnings, setNotifySubWarnings] = useState(true);
  const [digestEnabled, setDigestEnabled] = useState(false);
  const [digestFrequency, setDigestFrequency] = useState("daily");
  // (e) Cart recovery
  const [cartIdleMinutes, setCartIdleMinutes] = useState("60");
  const [cartMaxReminders, setCartMaxReminders] = useState("2");
  const [cartReminderDelayHours, setCartReminderDelayHours] = useState("24");
  // read-only
  const [broadcastDailyCap, setBroadcastDailyCap] = useState<string | null>(null);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [fieldError, setFieldError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [s, p] = await Promise.all([
        api<unknown>("/api/client/settings"),
        api<unknown>("/api/client/pages").catch(() => ({ pages: [] })),
      ]);
      const settings = ((s as { settings?: ClientSettings }).settings ?? s) as ClientSettings;
      setBusinessName(str(settings.business_name));
      setHandoffEmail(str(settings.handoff_notify_email ?? settings.handoff_notification_email));
      setTgToken("");
      setTgTokenSet(Boolean(settings.telegram_bot_token_set));
      setTgChatId(str(settings.telegram_chat_id));
      setTgOrders(settings.telegram_notify_orders !== false);
      setTgAiFailures(settings.telegram_notify_ai_failures !== false);
      setReplyDelay(numStr(settings.reply_delay_seconds, "0"));
      setHumanPause(numStr(settings.human_pause_minutes, "30"));
      setBpPhone(str(settings.business_phone));
      setBpAddress(str(settings.business_address));
      setBpWebsite(str(settings.business_website));
      setBpDelivery(str(settings.delivery_policy));
      setBpPayments(str(settings.payment_methods));
      setCmEnabled(settings.comment_dm_enabled === true);
      setCmKeywords(str(settings.comment_dm_keywords, "price,pp,দাম"));
      setCmMessage(str(settings.comment_dm_message));
      setCmHide(settings.comment_dm_hide_comment === true);
      setAdRefMap(str(settings.ad_ref_product_map));
      // (a)
      setWelcomeMessage(str(settings.welcome_message));
      setFallbackMessage(str(settings.fallback_message));
      // (b)
      setAiTemp(numStr(settings.ai_temperature, "0.7"));
      setAiMaxTokens(numStr(settings.ai_max_tokens, "1000"));
      setVisionTemp(numStr(settings.vision_temperature, "0.7"));
      setVisionMaxTokens(numStr(settings.vision_max_tokens, "1000"));
      // (c)
      const tz = str(settings.timezone, "Asia/Dhaka");
      setTimezone(tz);
      setStoredTz(tz);
      setDayHours(parseBusinessHours(str(settings.business_hours)));
      setOffHoursMode(str(settings.off_hours_mode, "disabled"));
      setAwayMessage(str(settings.away_message));
      setHolidayMode(bool(settings.holiday_mode, false));
      setHolidayMessage(str(settings.holiday_message));
      // (d)
      setHandoffTelegram(bool(settings.handoff_notify_telegram, true));
      setNotifyNewOrder(bool(settings.notify_new_order, true));
      setNotifyPaymentRequest(bool(settings.notify_payment_request, true));
      setNotifySubWarnings(bool(settings.notify_subscription_warnings, true));
      setDigestEnabled(bool(settings.digest_enabled, false));
      setDigestFrequency(str(settings.digest_frequency, "daily"));
      // (e)
      setCartIdleMinutes(numStr(settings.cart_idle_minutes, "60"));
      setCartMaxReminders(numStr(settings.cart_max_reminders, "2"));
      setCartReminderDelayHours(numStr(settings.cart_reminder_delay_hours, "24"));
      // read-only
      setBroadcastDailyCap(
        settings.broadcast_daily_cap === null || settings.broadcast_daily_cap === undefined
          ? null
          : String(settings.broadcast_daily_cap)
      );
      setTgTestMsg(null);
      setPages(unwrapKey<PageConnection>(p, ["pages"]));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const setDay = (key: string, patch: Partial<DayHours> | null) => {
    setDayHours((h) => {
      const next = { ...h };
      if (patch === null) delete next[key];
      else next[key] = { ...next[key], open: "09:00", close: "18:00", ...patch };
      return next;
    });
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setFieldError(null);
    const trimmedEmail = handoffEmail.trim();
    if (trimmedEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmedEmail)) {
      setFieldError("That handoff email address doesn't look valid.");
      return;
    }
    setSaving(true);
    try {
      const body: Record<string, unknown> = {
        business_name: businessName.trim(),
        handoff_notify_email: trimmedEmail,
        telegram_chat_id: tgChatId.trim(),
        telegram_notify_orders: tgOrders,
        telegram_notify_ai_failures: tgAiFailures,
      };
      if (tgToken.trim()) body.telegram_bot_token = tgToken.trim();
      const delayNum = Math.max(0, Math.min(300, parseInt(replyDelay || "0", 10) || 0));
      const pauseNum = Math.max(0, Math.min(1440, parseInt(humanPause || "0", 10) || 0));
      body.reply_delay_seconds = delayNum;
      body.human_pause_minutes = pauseNum;
      body.business_phone = bpPhone.trim();
      body.business_address = bpAddress.trim();
      body.business_website = bpWebsite.trim();
      body.delivery_policy = bpDelivery.trim();
      body.payment_methods = bpPayments.trim();
      body.comment_dm_enabled = cmEnabled;
      body.comment_dm_keywords = cmKeywords.trim();
      body.comment_dm_message = cmMessage.trim();
      body.comment_dm_hide_comment = cmHide;
      body.ad_ref_product_map = adRefMap.trim();
      // (a) Bot messages
      body.welcome_message = welcomeMessage.trim();
      body.fallback_message = fallbackMessage.trim();
      // (b) AI tuning
      body.ai_temperature = Math.max(0, Math.min(2, parseFloat(aiTemp) || 0));
      body.ai_max_tokens = Math.max(100, parseInt(aiMaxTokens || "1000", 10) || 1000);
      body.vision_temperature = Math.max(0, Math.min(2, parseFloat(visionTemp) || 0));
      body.vision_max_tokens = Math.max(100, parseInt(visionMaxTokens || "1000", 10) || 1000);
      // (c) Business hours
      body.timezone = timezone;
      body.business_hours = JSON.stringify(dayHours);
      body.off_hours_mode = offHoursMode;
      body.away_message = awayMessage.trim();
      body.holiday_mode = holidayMode;
      body.holiday_message = holidayMessage.trim();
      // (d) Notifications
      body.handoff_notify_telegram = handoffTelegram;
      body.notify_new_order = notifyNewOrder;
      body.notify_payment_request = notifyPaymentRequest;
      body.notify_subscription_warnings = notifySubWarnings;
      body.digest_enabled = digestEnabled;
      body.digest_frequency = digestFrequency;
      // (e) Cart recovery
      body.cart_idle_minutes = Math.max(5, parseInt(cartIdleMinutes || "60", 10) || 60);
      body.cart_max_reminders = Math.max(0, Math.min(5, parseInt(cartMaxReminders || "2", 10) || 0));
      body.cart_reminder_delay_hours = Math.max(1, parseInt(cartReminderDelayHours || "24", 10) || 24);
      setReplyDelay(String(delayNum));
      setHumanPause(String(pauseNum));
      await api("/api/client/settings", { method: "PUT", body: JSON.stringify(body) });
      setTgToken("");
      if (body.telegram_bot_token) setTgTokenSet(true);
      setStoredTz(timezone);
      toast.success("Settings saved.");
    } catch (err) {
      const msg = friendlyError(err);
      setFieldError(msg);
      toast.error(msg);
    } finally {
      setSaving(false);
    }
  };

  const testTelegram = async () => {
    setTgTesting(true);
    setTgTestMsg(null);
    try {
      const res = await api<{ ok?: boolean }>("/api/client/settings/telegram-test", { method: "POST" });
      setTgTestMsg(res.ok ? "Test message sent — check Telegram." : "Telegram did not accept the message. Check the token and chat ID.");
    } catch (e) {
      setTgTestMsg(friendlyError(e));
    } finally {
      setTgTesting(false);
    }
  };

  const disconnectTelegram = async () => {
    setFieldError(null);
    try {
      await api("/api/client/settings", {
        method: "PUT",
        body: JSON.stringify({ telegram_bot_token: "", telegram_chat_id: "" }),
      });
      setTgToken("");
      setTgTokenSet(false);
      setTgChatId("");
      toast.success("Telegram disconnected.");
    } catch (e) {
      const msg = friendlyError(e);
      setFieldError(msg);
      toast.error(msg);
    }
  };

  const toggleBot = async (page: PageConnection, next: boolean) => {
    setFieldError(null);
    setPages((ps) => ps.map((p) => (p.id === page.id ? { ...p, bot_enabled: next } : p)));
    try {
      await api(`/api/client/pages/${page.id}`, {
        method: "PUT",
        body: JSON.stringify({ bot_enabled: next }),
      });
    } catch (e) {
      setPages((ps) => ps.map((p) => (p.id === page.id ? { ...p, bot_enabled: !next } : p)));
      const msg = friendlyError(e);
      setFieldError(msg);
      toast.error(msg);
    }
  };

  if (loading) return <LoadingPanel label="Loading settings…" />;

  const tempSlider = (
    label: string,
    value: string,
    setValue: (v: string) => void,
    hint: string
  ) => (
    <Field label={label} hint={hint}>
      <div className="flex items-center gap-3">
        <input
          type="range"
          min={0}
          max={2}
          step={0.1}
          value={value}
          onChange={(e) => setValue(e.target.value)}
          aria-label={label}
          className="h-2 flex-1 cursor-pointer appearance-none rounded-full bg-slate-200 accent-brand-700"
        />
        <Input
          type="number"
          min={0}
          max={2}
          step={0.1}
          value={value}
          onChange={(e) => setValue(e.target.value)}
          aria-label={`${label} value`}
          className="w-20"
        />
      </div>
    </Field>
  );

  const toggleRow = (
    label: string,
    description: string,
    checked: boolean,
    onChange: (v: boolean) => void
  ) => (
    <div className="flex items-center justify-between gap-3 py-2">
      <div>
        <p className="text-sm font-medium text-slate-700">{label}</p>
        <p className="text-xs text-slate-500">{description}</p>
      </div>
      <Switch checked={checked} onChange={onChange} label={label} />
    </div>
  );

  return (
    <>
      <PageHeader title="Settings" description="Your business details and how Thunder Bot behaves." />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {!error && (
        <div className="max-w-2xl space-y-6">
          <form onSubmit={save} className="space-y-6">
            {/* ------------------------------ Business ------------------------------ */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Business</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                Used in emails and wherever the assistant refers to your store.
              </p>
              <div className="mt-4 space-y-4">
                <Field label="Business name">
                  <Input
                    value={businessName}
                    onChange={(e) => setBusinessName(e.target.value)}
                    placeholder="e.g. Dhaka Fashion House"
                  />
                </Field>
                <Field label="Timezone" hint="Dates across your dashboard are shown in this timezone.">
                  <Select value={timezone} onChange={(e) => setTimezone(e.target.value)}>
                    {COMMON_TIMEZONES.map((z) => (
                      <option key={z.value} value={z.value}>
                        {z.label}
                      </option>
                    ))}
                  </Select>
                </Field>
              </div>
            </div>

            {/* ---------------------------- Bot messages ---------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Bot messages</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                The first thing customers see, and what the AI says when it&apos;s stuck.
              </p>
              <div className="mt-4 space-y-4">
                <Field
                  label="Welcome message"
                  hint="Sent when someone opens the chat for the first time. Leave empty for the default."
                >
                  <Textarea
                    value={welcomeMessage}
                    onChange={(e) => setWelcomeMessage(e.target.value)}
                    placeholder="e.g. Welcome to Dhaka Fashion House! How can I help you today?"
                    rows={3}
                  />
                </Field>
                <Field
                  label="Fallback message"
                  hint="Used when the AI can't understand or answer confidently."
                >
                  <Textarea
                    value={fallbackMessage}
                    onChange={(e) => setFallbackMessage(e.target.value)}
                    placeholder="e.g. Sorry, I didn't quite get that — could you say it another way?"
                    rows={3}
                  />
                </Field>
              </div>
            </div>

            {/* ------------------------------ AI tuning ----------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">AI tuning</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                Control how creative the AI is and how long its replies can be.
              </p>
              <div className="mt-4 grid gap-4 sm:grid-cols-2">
                {tempSlider(
                  "Chat temperature",
                  aiTemp,
                  setAiTemp,
                  "0 = precise, 2 = creative. 0.7 works for most stores."
                )}
                <Field label="Max reply tokens" hint="Longer replies cost more. ~750 tokens ≈ a short paragraph.">
                  <Input
                    type="number"
                    min={100}
                    value={aiMaxTokens}
                    onChange={(e) => setAiMaxTokens(e.target.value)}
                  />
                </Field>
                {tempSlider(
                  "Vision temperature",
                  visionTemp,
                  setVisionTemp,
                  "Creativity when the AI looks at customer photos."
                )}
                <Field label="Max vision tokens" hint="Token budget for image understanding.">
                  <Input
                    type="number"
                    min={100}
                    value={visionMaxTokens}
                    onChange={(e) => setVisionMaxTokens(e.target.value)}
                  />
                </Field>
              </div>
            </div>

            {/* ---------------------------- Business hours --------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Business hours</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                When you&apos;re open — the AI answers &ldquo;are you open?&rdquo; from this, and
                off-hours mode decides what happens outside it.
              </p>
              <div className="mt-4 space-y-1">
                {DAYS.map((d) => {
                  const h = dayHours[d.key];
                  return (
                    <div
                      key={d.key}
                      className="flex flex-wrap items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-slate-50"
                    >
                      <label className="flex w-32 cursor-pointer items-center gap-2 text-sm font-medium text-slate-700">
                        <input
                          type="checkbox"
                          checked={!!h}
                          onChange={(e) => setDay(d.key, e.target.checked ? {} : null)}
                          className="h-4 w-4 rounded border-slate-300 accent-brand-700"
                        />
                        {d.label}
                      </label>
                      {h ? (
                        <>
                          <Input
                            type="time"
                            value={h.open}
                            onChange={(e) => setDay(d.key, { open: e.target.value })}
                            aria-label={`${d.label} opens at`}
                            className="w-32"
                          />
                          <span className="text-sm text-slate-400">to</span>
                          <Input
                            type="time"
                            value={h.close}
                            onChange={(e) => setDay(d.key, { close: e.target.value })}
                            aria-label={`${d.label} closes at`}
                            className="w-32"
                          />
                        </>
                      ) : (
                        <span className="text-sm text-slate-400">Closed</span>
                      )}
                    </div>
                  );
                })}
              </div>
              <div className="mt-4 grid gap-4 sm:grid-cols-2">
                <Field label="Off-hours mode" hint="What the bot does outside business hours.">
                  <Select value={offHoursMode} onChange={(e) => setOffHoursMode(e.target.value)}>
                    <option value="disabled">Normal — reply as usual</option>
                    <option value="pause">Pause — don't reply until open</option>
                    <option value="away_message">Send away message</option>
                  </Select>
                </Field>
              </div>
              {offHoursMode === "away_message" && (
                <div className="mt-4">
                  <Field label="Away message" hint="Sent instead of a normal reply when you're closed.">
                    <Textarea
                      value={awayMessage}
                      onChange={(e) => setAwayMessage(e.target.value)}
                      placeholder="e.g. We're closed right now — we'll get back to you at 10am!"
                      rows={2}
                    />
                  </Field>
                </div>
              )}
              <div className="mt-4 border-t border-slate-100 pt-4">
                {toggleRow(
                  "Holiday mode",
                  "When on, every chat gets the holiday message instead of a normal reply.",
                  holidayMode,
                  setHolidayMode
                )}
                {holidayMode && (
                  <div className="mt-2">
                    <Field label="Holiday message">
                      <Textarea
                        value={holidayMessage}
                        onChange={(e) => setHolidayMessage(e.target.value)}
                        placeholder="e.g. Happy Eid! We're on holiday until Saturday — leave a message and we'll reply then."
                        rows={2}
                      />
                    </Field>
                  </div>
                )}
              </div>
            </div>

            {/* ---------------------------- Notifications ---------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Notifications</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                What pings you, and where — email or Telegram.
              </p>
              <div className="mt-4">
                <Field
                  label="Handoff notification email"
                  hint="You get an email here the moment the AI hands a chat to you."
                  error={fieldError}
                >
                  <Input
                    type="email"
                    value={handoffEmail}
                    onChange={(e) => setHandoffEmail(e.target.value)}
                    placeholder="you@company.com"
                  />
                </Field>
              </div>
              <div className="mt-2 divide-y divide-slate-100">
                {toggleRow(
                  "Handoff alerts on Telegram",
                  "Send handoff alerts to your connected Telegram chat too.",
                  handoffTelegram,
                  setHandoffTelegram
                )}
                {toggleRow(
                  "New order alerts",
                  "Get notified the moment the AI takes an order.",
                  notifyNewOrder,
                  setNotifyNewOrder
                )}
                {toggleRow(
                  "Payment request alerts",
                  "Get notified when a client submits a payment claim.",
                  notifyPaymentRequest,
                  setNotifyPaymentRequest
                )}
                {toggleRow(
                  "Subscription warnings",
                  "Get notified before your plan renews, trials end, or payments go overdue.",
                  notifySubWarnings,
                  setNotifySubWarnings
                )}
                {toggleRow(
                  "Daily digest",
                  "One summary email instead of individual alerts.",
                  digestEnabled,
                  setDigestEnabled
                )}
              </div>
              {digestEnabled && (
                <div className="mt-2 max-w-xs">
                  <Field label="Digest frequency">
                    <Select value={digestFrequency} onChange={(e) => setDigestFrequency(e.target.value)}>
                      <option value="daily">Daily</option>
                      <option value="weekly">Weekly</option>
                    </Select>
                  </Field>
                </div>
              )}
            </div>

            {/* ---------------------------- Cart recovery ---------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Cart recovery</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                Nudge customers who started a checkout but never finished.
              </p>
              <div className="mt-4 grid gap-4 sm:grid-cols-3">
                <Field label="Idle minutes" hint="Cart counts as abandoned after this long.">
                  <Input
                    type="number"
                    min={5}
                    value={cartIdleMinutes}
                    onChange={(e) => setCartIdleMinutes(e.target.value)}
                  />
                </Field>
                <Field label="Max reminders" hint="Stop nudging after this many messages.">
                  <Input
                    type="number"
                    min={0}
                    max={5}
                    value={cartMaxReminders}
                    onChange={(e) => setCartMaxReminders(e.target.value)}
                  />
                </Field>
                <Field label="Delay between reminders (hours)" hint="Wait this long between nudges.">
                  <Input
                    type="number"
                    min={1}
                    value={cartReminderDelayHours}
                    onChange={(e) => setCartReminderDelayHours(e.target.value)}
                  />
                </Field>
              </div>
            </div>

            {/* --------------------------- Broadcast limits --------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Broadcast limits</h2>
              <div className="mt-2 flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-4 py-3">
                <div>
                  <p className="text-sm font-medium text-slate-700">Daily broadcast cap</p>
                  <p className="text-xs text-slate-500">
                    Set by the platform. Meta&apos;s 24-hour window still applies: broadcasts only
                    reach customers who messaged you in the last 24 hours.
                  </p>
                </div>
                <span className="shrink-0 rounded-full bg-brand-50 px-3 py-1 text-sm font-semibold text-brand-800">
                  {broadcastDailyCap ?? "—"}
                </span>
              </div>
            </div>

            {/* --------------------------- Business profile --------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Business profile</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                The AI answers questions about your store from these details — location, delivery, payment.
              </p>
              <div className="mt-4 grid gap-4 sm:grid-cols-2">
                <Field label="Phone" hint="Shown when customers ask how to reach you.">
                  <Input
                    value={bpPhone}
                    onChange={(e) => setBpPhone(e.target.value)}
                    placeholder="e.g. 01712345678"
                    inputMode="tel"
                  />
                </Field>
                <Field label="Website">
                  <Input
                    value={bpWebsite}
                    onChange={(e) => setBpWebsite(e.target.value)}
                    placeholder="e.g. https://yourshop.com"
                    inputMode="url"
                  />
                </Field>
              </div>
              <div className="mt-4">
                <Field label="Address" hint="Shop or office address.">
                  <Input
                    value={bpAddress}
                    onChange={(e) => setBpAddress(e.target.value)}
                    placeholder="e.g. House 12, Road 5, Dhanmondi, Dhaka"
                  />
                </Field>
              </div>
              <div className="mt-4">
                <Field label="Payment methods" hint="Comma separated, e.g. bKash, Nagad, COD.">
                  <Input
                    value={bpPayments}
                    onChange={(e) => setBpPayments(e.target.value)}
                    placeholder="e.g. bKash, Nagad, COD"
                  />
                </Field>
              </div>
              <div className="mt-4">
                <Field
                  label="Delivery policy"
                  hint="Charges, areas and timing — the AI quotes this when customers ask."
                >
                  <Textarea
                    value={bpDelivery}
                    onChange={(e) => setBpDelivery(e.target.value)}
                    placeholder="e.g. Inside Dhaka 60 taka (24h), outside Dhaka 120 taka (48-72h)"
                  />
                </Field>
              </div>
            </div>

            {/* ------------------------- Comment automation -------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <div className="flex items-center justify-between gap-4">
                <div>
                  <h2 className="text-sm font-semibold text-slate-900">Comment automation</h2>
                  <p className="mt-0.5 text-sm text-slate-500">
                    When someone comments with a trigger word, the Page sends them a private reply in Messenger.
                  </p>
                </div>
                <Switch checked={cmEnabled} onChange={setCmEnabled} label="Comment to DM" />
              </div>
              <div className="mt-4">
                <Field
                  label="Trigger keywords"
                  hint="Comma separated. Only comments containing one of these get a reply."
                >
                  <Input
                    value={cmKeywords}
                    onChange={(e) => setCmKeywords(e.target.value)}
                    placeholder="price,pp,দাম"
                  />
                </Field>
              </div>
              <div className="mt-4">
                <Field
                  label="Private reply message"
                  hint="Sent as a Messenger message from your Page. Keep it helpful, not spammy."
                >
                  <Textarea
                    value={cmMessage}
                    onChange={(e) => setCmMessage(e.target.value)}
                    placeholder="Thanks for your interest! I've sent you the details here in Messenger — just reply and I'll help you out."
                  />
                </Field>
              </div>
              <div className="mt-4 flex items-start justify-between gap-4">
                <div>
                  <p className="text-sm font-medium text-slate-700">Hide the comment after replying</p>
                  <p className="mt-0.5 text-sm text-slate-500">Moves the price discussion into DM.</p>
                </div>
                <Switch checked={cmHide} onChange={setCmHide} label="Hide the comment after replying" />
              </div>
              <p className="mt-4 text-xs text-slate-400">
                Guardrails are always on: max one DM per person per day, and your Page needs the
                Pages Manage Posts permission for private replies.
              </p>
            </div>

            {/* ------------------------- Ad to product mapping ------------------------ */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <div>
                <h2 className="text-sm font-semibold text-slate-900">Ad to product mapping</h2>
                <p className="mt-0.5 text-sm text-slate-500">
                  Tell the AI which product each ad is about, so it answers price and detail
                  questions for the right product when a customer arrives from an ad.
                </p>
              </div>
              <div className="mt-4">
                <Field
                  label="Ad ref map (JSON)"
                  hint="Maps the ad ref parameter to a product name. Matched case-insensitively."
                >
                  <Textarea
                    value={adRefMap}
                    onChange={(e) => setAdRefMap(e.target.value)}
                    placeholder={'{"eid-sale": "Demo Backpack", "mug-ad": "Demo Ceramic Mug"}'}
                    rows={3}
                  />
                </Field>
              </div>
              <p className="mt-4 text-xs text-slate-400">
                When no ref matches, the AI falls back to guessing from your catalog names.
              </p>
            </div>

            {/* ------------------------- Telegram notifications ------------------------ */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <div className="flex items-center justify-between">
                <div>
                  <h2 className="text-sm font-semibold text-slate-900">Telegram notifications</h2>
                  <p className="mt-0.5 text-sm text-slate-500">
                    Get instant alerts when a new order arrives or the AI hits an error.
                  </p>
                </div>
                {tgTokenSet && (
                  <span className="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">
                    Connected
                  </span>
                )}
              </div>
              <div className="mt-4 space-y-4">
                <Field
                  label="Bot token"
                  hint="From @BotFather on Telegram. Saved encrypted — we never show it again."
                >
                  <Input
                    type="password"
                    value={tgToken}
                    onChange={(e) => setTgToken(e.target.value)}
                    placeholder={tgTokenSet ? "•••••••• (saved — paste a new one to replace)" : "e.g. 123456:ABC-DEF..."}
                    autoComplete="off"
                  />
                </Field>
                <Field
                  label="Chat ID"
                  hint="Your user ID, group ID, or channel (e.g. 123456789). Message @userinfobot to find yours."
                >
                  <Input
                    value={tgChatId}
                    onChange={(e) => setTgChatId(e.target.value)}
                    placeholder="e.g. 123456789"
                    inputMode="numeric"
                  />
                </Field>
                <div className="space-y-3">
                  <label className="flex items-center justify-between gap-3 text-sm text-slate-600">
                    New order alerts
                    <Switch checked={tgOrders} onChange={setTgOrders} label="New order alerts" />
                  </label>
                  <label className="flex items-center justify-between gap-3 text-sm text-slate-600">
                    AI failure alerts
                    <Switch checked={tgAiFailures} onChange={setTgAiFailures} label="AI failure alerts" />
                  </label>
                </div>
                {tgTestMsg && (
                  <p className="text-sm text-slate-600" role="status">{tgTestMsg}</p>
                )}
                <div className="flex flex-wrap items-center gap-2">
                  <Button type="button" onClick={testTelegram} loading={tgTesting} disabled={!tgTokenSet && !tgToken.trim()}>
                    Send test message
                  </Button>
                  {tgTokenSet && (
                    <Button type="button" variant="ghost" onClick={disconnectTelegram}>
                      Disconnect
                    </Button>
                  )}
                </div>
                <p className="text-xs text-slate-400">
                  Save changes first if you edited the token or chat ID, then send a test message.
                </p>
              </div>
            </div>

            {/* ------------------------------ AI behaviour ---------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">AI behaviour</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                How the AI shares the chat with your human team.
              </p>
              <div className="mt-4 grid gap-4 sm:grid-cols-2">
                <Field
                  label="Reply delay (seconds)"
                  hint="Wait this long before the AI replies — gives your team a window to jump in first."
                >
                  <Input
                    type="number"
                    min={0}
                    max={300}
                    value={replyDelay}
                    onChange={(e) => setReplyDelay(e.target.value)}
                  />
                </Field>
                <Field
                  label="Human takeover pause (minutes)"
                  hint="When someone from your team replies in the chat, the AI stays silent for this long."
                >
                  <Input
                    type="number"
                    min={0}
                    max={1440}
                    value={humanPause}
                    onChange={(e) => setHumanPause(e.target.value)}
                  />
                </Field>
              </div>
            </div>

            {/* --------------------------- Auto-reply per Page -------------------------- */}
            <div className="rounded-xl border border-slate-200 bg-white p-6">
              <h2 className="text-sm font-semibold text-slate-900">Auto-reply per Page</h2>
              <p className="mt-0.5 text-sm text-slate-500">
                Turn the AI on or off for each connected Facebook Page.
              </p>
              <div className="mt-4 space-y-3">
                {pages.length === 0 && (
                  <p className="text-sm text-slate-500">
                    No Pages connected yet.{" "}
                    <a href="/client/pages" className="font-medium text-brand-700 hover:text-brand-800">
                      Connect one
                    </a>{" "}
                    to control auto-reply here.
                  </p>
                )}
                {pages.map((p) => {
                  const botOn = p.bot_enabled !== false;
                  return (
                    <div
                      key={p.id}
                      className="flex items-center justify-between gap-3 rounded-lg border border-slate-200 px-4 py-3"
                    >
                      <div className="min-w-0">
                        <p className="truncate text-sm font-medium text-slate-900">{pageDisplayName(p)}</p>
                        {p.page_id && <p className="font-mono text-xs text-slate-500">{p.page_id}</p>}
                      </div>
                      <label className="flex shrink-0 items-center gap-2.5 text-sm text-slate-600">
                        {botOn ? "On" : "Off"}
                        <Switch
                          checked={botOn}
                          onChange={(v) => toggleBot(p, v)}
                          label={`Auto-reply for ${pageDisplayName(p)}`}
                        />
                      </label>
                    </div>
                  );
                })}
              </div>
            </div>

            {fieldError && (
              <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
                {fieldError}
              </p>
            )}

            <div className="flex justify-end pb-2">
              <Button type="submit" loading={saving}>
                Save settings
              </Button>
            </div>
          </form>
        </div>
      )}
    </>
  );
}
