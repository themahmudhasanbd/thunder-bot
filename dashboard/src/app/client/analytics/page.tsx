"use client";

import { useCallback, useEffect, useState, type ReactNode } from "react";
import { Cpu, DollarSign, HandHelping, MessagesSquare, ShoppingBag, Timer, Users } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import {
  formatDuration,
  formatTaka,
  normalizeAnalytics,
  type AnalyticsData,
  type AnalyticsFunnel,
  type AnalyticsOrderDay,
} from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { StatCard } from "@/components/ui/StatCard";
import { Button } from "@/components/ui/Button";
import { EmptyState } from "@/components/ui/EmptyState";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { cn } from "@/lib/cn";

const RANGES = [7, 30, 90];

function shortDate(iso: string): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "";
  return d.toLocaleDateString("en-GB", { day: "numeric", month: "short" });
}

/** Stacked inbound/outbound bars, hand-rolled SVG — no chart dependencies. */
function MessagesChart({ days }: { days: AnalyticsData["messages_per_day"] }) {
  const W = 720;
  const H = 240;
  const padL = 36;
  const padB = 26;
  const padT = 12;
  const chartW = W - padL - 8;
  const chartH = H - padT - padB;
  const max = Math.max(1, ...days.map((d) => d.inbound + d.outbound));
  const slot = chartW / Math.max(1, days.length);
  const barW = Math.max(2, Math.min(28, slot * 0.62));
  const ticks = [0, 0.5, 1].map((f) => Math.round(max * f));

  return (
    <div>
      <div className="mb-3 flex items-center gap-5 text-xs text-slate-500">
        <span className="inline-flex items-center gap-1.5">
          <span className="h-2.5 w-2.5 rounded-sm bg-brand-700" aria-hidden />
          Inbound (customers)
        </span>
        <span className="inline-flex items-center gap-1.5">
          <span className="h-2.5 w-2.5 rounded-sm bg-brand-300" aria-hidden />
          Outbound (bot)
        </span>
      </div>
      <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label="Messages per day chart">
        {ticks.map((t) => {
          const y = padT + chartH - (t / max) * chartH;
          return (
            <g key={t}>
              <line x1={padL} y1={y} x2={W - 8} y2={y} stroke="#e2e8f0" strokeWidth={1} />
              <text x={padL - 8} y={y + 4} textAnchor="end" fontSize={11} fill="#94a3b8">
                {t}
              </text>
            </g>
          );
        })}
        {days.map((d, i) => {
          const total = d.inbound + d.outbound;
          const totalH = (total / max) * chartH;
          const inH = total > 0 ? (d.inbound / total) * totalH : 0;
          const x = padL + i * slot + (slot - barW) / 2;
          const y = padT + chartH - totalH;
          return (
            <g key={d.date || i}>
              <title>{`${shortDate(d.date)} — ${d.inbound} inbound, ${d.outbound} outbound`}</title>
              <rect x={x} y={y} width={barW} height={Math.max(0, totalH - inH)} rx={2} fill="#93b4e8" />
              <rect
                x={x}
                y={y + Math.max(0, totalH - inH)}
                width={barW}
                height={Math.max(0, inH)}
                rx={2}
                fill="#213f91"
              />
              {(days.length <= 31 ? i % Math.ceil(days.length / 10 || 1) === 0 : i % 15 === 0) && (
                <text x={x + barW / 2} y={H - 8} textAnchor="middle" fontSize={10} fill="#94a3b8">
                  {shortDate(d.date)}
                </text>
              )}
            </g>
          );
        })}
      </svg>
    </div>
  );
}

/** Three-stage sales funnel: chats started -> got a reply -> placed an order. */
function FunnelSteps({ funnel }: { funnel: AnalyticsFunnel }) {
  const steps = [
    { label: "Chats started", value: funnel.started, sub: "customers who messaged" },
    {
      label: "Got a reply",
      value: funnel.engaged,
      sub: `${(funnel.reply_rate * 100).toFixed(1)}% of chats`,
    },
    {
      label: "Placed an order",
      value: funnel.ordered,
      sub: `${(funnel.conversion_rate * 100).toFixed(1)}% of chats`,
    },
  ];
  return (
    <div>
      <div className="mt-4 grid gap-3 sm:grid-cols-3">
        {steps.map((s, i) => (
          <div key={s.label} className="relative rounded-xl bg-slate-50 p-4 ring-1 ring-inset ring-slate-200">
            <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
              Step {i + 1} — {s.label}
            </p>
            <p className="mt-1 text-3xl font-bold text-slate-900">{s.value}</p>
            <p className="mt-0.5 text-xs text-slate-500">{s.sub}</p>
          </div>
        ))}
      </div>
      {funnel.no_reply > 0 && (
        <p className="mt-3 text-sm text-amber-700">
          {funnel.no_reply} {funnel.no_reply === 1 ? "chat" : "chats"} got no reply — potential lost sales.
        </p>
      )}
    </div>
  );
}

/** Simple daily order bars, hand-rolled SVG — no chart dependencies. */
function OrdersChart({ days }: { days: AnalyticsOrderDay[] }) {
  const W = 720;
  const H = 200;
  const padL = 36;
  const padB = 26;
  const padT = 12;
  const chartW = W - padL - 8;
  const chartH = H - padT - padB;
  const max = Math.max(1, ...days.map((d) => d.orders));
  const slot = chartW / Math.max(1, days.length);
  const barW = Math.max(2, Math.min(28, slot * 0.62));
  const ticks = [0, 0.5, 1].map((f) => Math.round(max * f));

  return (
    <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label="Orders per day chart">
      {ticks.map((t) => {
        const y = padT + chartH - (t / max) * chartH;
        return (
          <g key={t}>
            <line x1={padL} y1={y} x2={W - 8} y2={y} stroke="#e2e8f0" strokeWidth={1} />
            <text x={padL - 8} y={y + 4} textAnchor="end" fontSize={11} fill="#94a3b8">
              {t}
            </text>
          </g>
        );
      })}
      {days.map((d, i) => {
        const h = (d.orders / max) * chartH;
        const x = padL + i * slot + (slot - barW) / 2;
        const y = padT + chartH - h;
        return (
          <g key={d.date || i}>
            <title>{`${shortDate(d.date)} — ${d.orders} orders, ${formatTaka(d.revenue)}`}</title>
            <rect x={x} y={y} width={barW} height={Math.max(0, h)} rx={2} fill="#213f91" />
            {(days.length <= 31 ? i % Math.ceil(days.length / 10 || 1) === 0 : i % 15 === 0) && (
              <text x={x + barW / 2} y={H - 8} textAnchor="middle" fontSize={10} fill="#94a3b8">
                {shortDate(d.date)}
              </text>
            )}
          </g>
        );
      })}
    </svg>
  );
}

/** AI usage & cost section — per-client token analytics. */

type UsageDay = { date: string; tokens: number; cost_usd: number; conversations: number };
type UsageModel = { model: string; tokens: number; cost_usd: number; calls: number };
type UsageKind = { kind: string; tokens: number; cost_usd: number; calls: number };
type UsageTopConv = {
  conversation_id: string;
  psid: string | null;
  channel: string | null;
  messages: number;
  tokens: number;
  cost_usd: number;
  calls: number;
};
type UsageTotals = {
  prompt_tokens: number;
  completion_tokens: number;
  total_tokens: number;
  estimated_cost_usd: number;
  ai_calls: number;
  conversations: number;
  conversations_with_ai: number;
  messages_in: number;
  messages_out: number;
  messages: number;
  cost_per_conversation_usd: number;
  tokens_per_conversation: number;
  cost_per_message_usd: number;
};
type UsageData = {
  range_days: number;
  totals: UsageTotals;
  per_day: UsageDay[];
  by_model: UsageModel[];
  by_kind: UsageKind[];
  top_conversations: UsageTopConv[];
};

function formatTokens(n: number): string {
  if (n >= 1_000_000) return `${(n / 1_000_000).toFixed(2)}M`;
  if (n >= 1_000) return `${(n / 1_000).toFixed(1)}K`;
  return String(n);
}

function formatUsd(n: number): string {
  if (n === 0) return "$0";
  if (n < 0.01) return `$${n.toFixed(4)}`;
  return `$${n.toFixed(2)}`;
}

const KIND_LABELS: Record<string, string> = {
  chat: "Chat replies",
  vision: "Photo matching",
  summary: "Summaries",
  memory: "Memory",
  support: "Support agent",
};

/** Daily token bars, hand-rolled SVG — matches the page's existing charts. */
function TokensChart({ days }: { days: UsageDay[] }) {
  const W = 720;
  const H = 200;
  const padL = 44;
  const padB = 26;
  const padT = 12;
  const chartW = W - padL - 8;
  const chartH = H - padT - padB;
  const max = Math.max(1, ...days.map((d) => d.tokens));
  const slot = chartW / Math.max(1, days.length);
  const barW = Math.max(2, Math.min(28, slot * 0.62));
  const ticks = [0, 0.5, 1].map((f) => Math.round(max * f));

  return (
    <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label="Tokens per day chart">
      {ticks.map((t) => {
        const y = padT + chartH - (t / max) * chartH;
        return (
          <g key={t}>
            <line x1={padL} y1={y} x2={W - 8} y2={y} stroke="#e2e8f0" strokeWidth={1} />
            <text x={padL - 8} y={y + 4} textAnchor="end" fontSize={11} fill="#94a3b8">
              {formatTokens(t)}
            </text>
          </g>
        );
      })}
      {days.map((d, i) => {
        const h = (d.tokens / max) * chartH;
        const x = padL + i * slot + (slot - barW) / 2;
        const y = padT + chartH - h;
        return (
          <g key={d.date || i}>
            <title>{`${shortDate(d.date)} — ${formatTokens(d.tokens)} tokens, ${formatUsd(d.cost_usd)}`}</title>
            <rect x={x} y={y} width={barW} height={Math.max(0, h)} rx={2} fill="#7c3aed" />
            {(days.length <= 31 ? i % Math.ceil(days.length / 10 || 1) === 0 : i % 15 === 0) && (
              <text x={x + barW / 2} y={H - 8} textAnchor="middle" fontSize={10} fill="#94a3b8">
                {shortDate(d.date)}
              </text>
            )}
          </g>
        );
      })}
    </svg>
  );
}

function UsageTable<T extends Record<string, unknown>>({
  headers,
  rows,
  renderRow,
}: {
  headers: string[];
  rows: T[];
  renderRow: (row: T) => ReactNode[];
}) {
  if (rows.length === 0) {
    return <p className="py-4 text-center text-sm text-slate-400">No data yet.</p>;
  }
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b border-slate-100 text-left text-xs uppercase tracking-wide text-slate-400">
            {headers.map((h) => (
              <th key={h} className="px-3 py-2 font-medium first:pl-0 last:pr-0 last:text-right">
                {h}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, i) => (
            <tr key={i} className="border-b border-slate-50 last:border-0">
              {renderRow(row).map((cell, j) => (
                <td
                  key={j}
                  className="px-3 py-2.5 text-slate-700 first:pl-0 last:pr-0 last:text-right last:font-medium last:text-slate-900"
                >
                  {cell}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function AiUsageSection({ days }: { days: number }) {
  const [usage, setUsage] = useState<UsageData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<UsageData>(`/api/client/analytics/usage?range=${days}`);
      setUsage(res);
    } catch (e) {
      setError(friendlyError(e));
      setUsage(null);
    } finally {
      setLoading(false);
    }
  }, [days]);

  useEffect(() => {
    load();
  }, [load]);

  const t = usage?.totals;

  return (
    <div className="mt-6 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
      <div className="flex items-baseline justify-between gap-3">
        <div>
          <h2 className="text-base font-semibold text-slate-900">AI usage &amp; cost</h2>
          <p className="mt-0.5 text-sm text-slate-500">
            Tokens your assistant used in the last {days} days. Costs are estimated from model
            pricing — your gateway may bill differently.
          </p>
        </div>
      </div>

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading usage…" />
      ) : !usage || !t ? (
        <EmptyState
          title="No usage data yet"
          description="Token stats appear here once your assistant starts replying to customers."
        />
      ) : (
        <>
          <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
              label="Total tokens"
              value={formatTokens(t.total_tokens)}
              icon={Cpu}
              hint={`${formatTokens(t.prompt_tokens)} in · ${formatTokens(t.completion_tokens)} out`}
            />
            <StatCard
              label="Est. AI cost"
              value={formatUsd(t.estimated_cost_usd)}
              icon={DollarSign}
              hint={`${t.ai_calls} AI calls`}
            />
            <StatCard
              label="Cost / conversation"
              value={formatUsd(t.cost_per_conversation_usd)}
              icon={MessagesSquare}
              hint={`${t.conversations} conversations`}
            />
            <StatCard
              label="Tokens / conversation"
              value={formatTokens(t.tokens_per_conversation)}
              icon={Users}
              hint={`${formatUsd(t.cost_per_message_usd)} / message`}
            />
          </div>

          <div className="mt-6">
            <h3 className="text-sm font-semibold text-slate-900">Tokens per day</h3>
            <div className="mt-3">
              <TokensChart days={usage.per_day} />
            </div>
          </div>

          {usage.by_kind.length > 0 && (
            <div className="mt-6">
              <h3 className="text-sm font-semibold text-slate-900">Usage by task</h3>
              <div className="mt-3 flex flex-wrap gap-2">
                {usage.by_kind.map((k) => (
                  <span
                    key={k.kind}
                    className="inline-flex items-center gap-2 rounded-full bg-slate-50 px-3 py-1.5 text-xs text-slate-600 ring-1 ring-inset ring-slate-200"
                  >
                    <span className="font-medium text-slate-900">
                      {KIND_LABELS[k.kind] ?? k.kind}
                    </span>
                    {formatTokens(k.tokens)} · {formatUsd(k.cost_usd)}
                  </span>
                ))}
              </div>
            </div>
          )}

          <div className="mt-6 grid gap-6 lg:grid-cols-2">
            <div>
              <h3 className="text-sm font-semibold text-slate-900">By model</h3>
              <div className="mt-2">
                <UsageTable
                  headers={["Model", "Calls", "Tokens", "Est. cost"]}
                  rows={usage.by_model}
                  renderRow={(m) => [
                    <span key="m" className="font-mono text-xs">{m.model || "unknown"}</span>,
                    String(m.calls),
                    formatTokens(m.tokens),
                    formatUsd(m.cost_usd),
                  ]}
                />
              </div>
            </div>
            <div>
              <h3 className="text-sm font-semibold text-slate-900">Top conversations by tokens</h3>
              <div className="mt-2">
                <UsageTable
                  headers={["Chat", "Msgs", "Tokens", "Est. cost"]}
                  rows={usage.top_conversations}
                  renderRow={(c) => [
                    <span key="c">
                      {c.channel === "instagram" ? "IG " : ""}
                      {c.psid ?? c.conversation_id.slice(0, 8)}
                    </span>,
                    String(c.messages),
                    formatTokens(c.tokens),
                    formatUsd(c.cost_usd),
                  ]}
                />
              </div>
            </div>
          </div>
        </>
      )}
    </div>
  );
}

export default function ClientAnalyticsPage() {
  const [days, setDays] = useState(30);
  const [data, setData] = useState<AnalyticsData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>(`/api/client/analytics?range=${days}`);
      setData(normalizeAnalytics(res));
    } catch (e) {
      setError(friendlyError(e));
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [days]);

  useEffect(() => {
    load();
  }, [load]);

  const t = data?.totals;
  const handoffRate = t ? `${(t.handoff_rate * 100).toFixed(1)}%` : "—";

  return (
    <>
      <PageHeader
        title="Analytics"
        description="How your Messenger assistant is performing."
        actions={
          <div className="flex gap-1 rounded-lg border border-slate-200 bg-white p-1" role="group" aria-label="Date range">
            {RANGES.map((r) => (
              <button
                key={r}
                onClick={() => setDays(r)}
                className={cn(
                  "rounded-md px-3 py-1.5 text-sm font-medium transition-colors",
                  days === r ? "bg-brand-700 text-white" : "text-slate-600 hover:bg-slate-100"
                )}
                aria-pressed={days === r}
              >
                {r}d
              </button>
            ))}
          </div>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading analytics…" />
      ) : !data ? (
        <div className="rounded-xl border border-slate-200 bg-white">
          <EmptyState
            title="No analytics yet"
            description="Stats appear here once customers start chatting with your assistant."
          />
        </div>
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <StatCard label="Conversations" value={String(t?.conversations ?? 0)} icon={Users} />
            <StatCard
              label="Messages"
              value={String((t?.messages_in ?? 0) + (t?.messages_out ?? 0))}
              icon={MessagesSquare}
              hint={`${t?.messages_in ?? 0} in · ${t?.messages_out ?? 0} out`}
            />
            <StatCard
              label="Handoffs"
              value={String(t?.handoffs ?? 0)}
              icon={HandHelping}
              hint={`${handoffRate} of conversations`}
            />
            <StatCard
              label="Orders"
              value={String(t?.orders ?? 0)}
              icon={ShoppingBag}
              hint={t && t.orders_total > 0 ? `${formatTaka(t.orders_total)} total` : "no revenue yet"}
            />
            <StatCard
              label="Median first response"
              value={formatDuration(data.median_first_response_seconds)}
              icon={Timer}
              hint="AI reply to first customer message"
            />
          </div>

          <div className="mt-6 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 className="text-base font-semibold text-slate-900">Sales funnel</h2>
            <p className="mt-0.5 text-sm text-slate-500">
              Which chats turned into orders in the last {data.range_days} days.
            </p>
            <FunnelSteps funnel={data.funnel} />
          </div>

          <div className="mt-6 grid gap-4 sm:grid-cols-2">
            <div className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
              <h2 className="text-base font-semibold text-slate-900">AI handled</h2>
              <p className="mt-0.5 text-sm text-slate-500">Chats with no human involvement.</p>
              <p className="mt-3 text-3xl font-bold text-slate-900">
                {data.ai_vs_human.ai_only_conversations}
                <span className="ml-2 text-sm font-normal text-slate-500">chats</span>
              </p>
              <p className="mt-2 text-sm text-slate-600">
                {data.ai_vs_human.ai_orders} orders · {formatTaka(data.ai_vs_human.ai_revenue)}
              </p>
            </div>
            <div className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
              <h2 className="text-base font-semibold text-slate-900">Human touched</h2>
              <p className="mt-0.5 text-sm text-slate-500">Chats where your team stepped in.</p>
              <p className="mt-3 text-3xl font-bold text-slate-900">
                {data.ai_vs_human.human_touched_conversations}
                <span className="ml-2 text-sm font-normal text-slate-500">chats</span>
              </p>
              <p className="mt-2 text-sm text-slate-600">
                {data.ai_vs_human.human_orders} orders · {formatTaka(data.ai_vs_human.human_revenue)}
              </p>
            </div>
          </div>

          <div className="mt-6 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
            <div className="flex items-baseline justify-between gap-3">
              <div>
                <h2 className="text-base font-semibold text-slate-900">Orders per day</h2>
                <p className="mt-0.5 text-sm text-slate-500">
                  Avg order value {formatTaka(data.attribution.avg_order_value)} ·{" "}
                  {data.attribution.unattributed_orders} manual{" "}
                  {data.attribution.unattributed_orders === 1 ? "order" : "orders"} not linked to a chat.
                </p>
              </div>
            </div>
            <div className="mt-4">
              {data.orders_per_day.length === 0 ? (
                <EmptyState
                  title="No order data"
                  description="Daily order counts will show up here once orders start flowing."
                />
              ) : (
                <OrdersChart days={data.orders_per_day} />
              )}
            </div>
          </div>

          <div className="mt-6 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 className="text-base font-semibold text-slate-900">Messages per day</h2>
            <p className="mt-0.5 text-sm text-slate-500">Last {data.range_days} days.</p>
            <div className="mt-4">
              {data.messages_per_day.length === 0 ? (
                <EmptyState
                  title="No message data"
                  description="Daily message counts will show up here once chats start flowing."
                />
              ) : (
                <MessagesChart days={data.messages_per_day} />
              )}
            </div>
          </div>

          <AiUsageSection days={days} />

          <div className="mt-6 flex justify-end">
            <Button variant="secondary" size="sm" onClick={load}>
              Refresh
            </Button>
          </div>
        </>
      )}
    </>
  );
}
