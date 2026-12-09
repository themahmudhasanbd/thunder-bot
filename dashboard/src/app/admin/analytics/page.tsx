"use client";

import { useCallback, useEffect, useState } from "react";
import {
  Cpu,
  DollarSign,
  MessagesSquare,
  ShoppingBag,
  TrendingUp,
  Users,
} from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { PageHeader } from "@/components/ui/PageHeader";
import { StatCard } from "@/components/ui/StatCard";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { EmptyState } from "@/components/ui/EmptyState";
import { cn } from "@/lib/cn";

interface Totals {
  conversations: number;
  messages_in: number;
  messages_out: number;
  handoffs: number;
  handoff_rate: number;
  orders: number;
  orders_total: number;
}

interface Funnel {
  started: number;
  engaged: number;
  ordered: number;
  no_reply: number;
  reply_rate: number;
  conversion_rate: number;
}

interface Attribution {
  attributed_orders: number;
  attributed_revenue: number;
  unattributed_orders: number;
  avg_order_value: number;
}

interface AnalyticsData {
  range_days: number;
  totals: Totals;
  funnel: Funnel;
  attribution: Attribution;
  median_first_response_seconds: number | null;
}

interface UsageTotals {
  total_tokens: number;
  estimated_cost_usd: number;
  ai_calls: number;
  conversations_with_ai: number;
}

interface UsageModel {
  model: string;
  tokens: number;
  cost_usd: number;
  calls: number;
}

interface UsageKind {
  kind: string;
  tokens: number;
  cost_usd: number;
  calls: number;
}

interface UsageData {
  totals: UsageTotals;
  by_model: UsageModel[];
  by_kind: UsageKind[];
}

const RANGES = [7, 30, 90];

const KIND_LABELS: Record<string, string> = {
  chat: "Chat",
  vision: "Vision",
  summary: "Summaries",
  memory: "Memory",
  support: "Support agent",
};

function formatTokens(n: number): string {
  if (n >= 1_000_000) return `${(n / 1_000_000).toFixed(1)}M`;
  if (n >= 1_000) return `${(n / 1_000).toFixed(1)}k`;
  return String(n);
}

function formatUsd(n: number): string {
  return `$${Number(n).toFixed(2)}`;
}

function formatTaka(n: number): string {
  return `৳${Number(n).toLocaleString()}`;
}

function pct(r: number): string {
  return `${(r * 100).toFixed(1)}%`;
}

export default function AdminAnalyticsPage() {
  const [days, setDays] = useState(30);
  const [data, setData] = useState<AnalyticsData | null>(null);
  const [usage, setUsage] = useState<UsageData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [a, u] = await Promise.all([
        api<AnalyticsData>(`/api/admin/analytics?range=${days}`),
        api<UsageData>(`/api/admin/analytics/usage?range=${days}`),
      ]);
      setData(a);
      setUsage(u);
    } catch (e) {
      setError(friendlyError(e));
      setData(null);
      setUsage(null);
    } finally {
      setLoading(false);
    }
  }, [days]);

  useEffect(() => {
    load();
  }, [load]);

  const t = data?.totals;
  const ut = usage?.totals;

  return (
    <>
      <PageHeader
        title="Platform analytics"
        description="Every workspace combined — conversations, orders, revenue, and AI cost."
        actions={
          <div className="flex gap-1 rounded-lg bg-slate-100 p-1">
            {RANGES.map((r) => (
              <button
                key={r}
                onClick={() => setDays(r)}
                className={cn(
                  "rounded-md px-3 py-1.5 text-sm font-medium transition",
                  days === r ? "bg-white text-slate-900 shadow-sm" : "text-slate-500 hover:text-slate-800"
                )}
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
      ) : !data || !t ? (
        <EmptyState title="No data yet" description="Analytics appear once workspaces start chatting." />
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Conversations" value={t.conversations.toLocaleString()} icon={Users} hint={`Last ${days} days`} />
            <StatCard
              label="Messages"
              value={(t.messages_in + t.messages_out).toLocaleString()}
              icon={MessagesSquare}
              hint={`${t.messages_in.toLocaleString()} in · ${t.messages_out.toLocaleString()} out`}
            />
            <StatCard
              label="Orders"
              value={t.orders.toLocaleString()}
              icon={ShoppingBag}
              hint={`Conversion ${pct(data.funnel.conversion_rate)}`}
            />
            <StatCard
              label="Revenue"
              value={formatTaka(t.orders_total)}
              icon={TrendingUp}
              hint={`Avg order ${formatTaka(data.attribution.avg_order_value)}`}
            />
          </div>

          <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
              label="AI tokens"
              value={formatTokens(ut?.total_tokens ?? 0)}
              icon={Cpu}
              hint={`${ut?.ai_calls?.toLocaleString() ?? 0} AI calls`}
            />
            <StatCard
              label="Est. AI cost"
              value={formatUsd(ut?.estimated_cost_usd ?? 0)}
              icon={DollarSign}
              hint="Estimated from model pricing"
            />
            <StatCard
              label="Handoff rate"
              value={pct(t.handoff_rate)}
              icon={MessagesSquare}
              hint={`${t.handoffs.toLocaleString()} handoffs`}
            />
            <StatCard
              label="Reply rate"
              value={pct(data.funnel.reply_rate)}
              icon={Users}
              hint={`${data.funnel.engaged.toLocaleString()} engaged`}
            />
          </div>

          <div className="mt-6 grid gap-6 lg:grid-cols-2">
            <div className="rounded-xl border border-slate-200 bg-white p-5">
              <h3 className="text-sm font-semibold text-slate-900">Conversation funnel</h3>
              <div className="mt-3 space-y-2.5">
                {[
                  { label: "Started", value: data.funnel.started },
                  { label: "Engaged (replied)", value: data.funnel.engaged },
                  { label: "Ordered", value: data.funnel.ordered },
                  { label: "No reply", value: data.funnel.no_reply },
                ].map((s) => (
                  <div key={s.label}>
                    <div className="flex items-center justify-between text-sm">
                      <span className="text-slate-600">{s.label}</span>
                      <span className="font-medium text-slate-900">{s.value.toLocaleString()}</span>
                    </div>
                    <div className="mt-1 h-2 overflow-hidden rounded-full bg-slate-100">
                      <div
                        className="h-full rounded-full bg-brand-600"
                        style={{
                          width: `${data.funnel.started > 0 ? (s.value / data.funnel.started) * 100 : 0}%`,
                        }}
                      />
                    </div>
                  </div>
                ))}
              </div>
            </div>

            <div className="rounded-xl border border-slate-200 bg-white p-5">
              <h3 className="text-sm font-semibold text-slate-900">AI usage by task</h3>
              {usage && usage.by_kind.length > 0 ? (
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
              ) : (
                <p className="mt-3 text-sm text-slate-500">No AI usage yet.</p>
              )}
              <h3 className="mt-6 text-sm font-semibold text-slate-900">By model</h3>
              {usage && usage.by_model.length > 0 ? (
                <div className="mt-2 overflow-x-auto">
                  <table className="w-full min-w-[420px] text-sm">
                    <thead>
                      <tr className="border-b border-slate-100 text-left text-xs text-slate-400">
                        <th className="py-2 pr-3 font-medium">Model</th>
                        <th className="py-2 pr-3 font-medium">Calls</th>
                        <th className="py-2 pr-3 font-medium">Tokens</th>
                        <th className="py-2 font-medium">Est. cost</th>
                      </tr>
                    </thead>
                    <tbody>
                      {usage.by_model.map((m) => (
                        <tr key={m.model} className="border-b border-slate-50">
                          <td className="py-2 pr-3 font-mono text-xs">{m.model || "unknown"}</td>
                          <td className="py-2 pr-3">{m.calls.toLocaleString()}</td>
                          <td className="py-2 pr-3">{formatTokens(m.tokens)}</td>
                          <td className="py-2">{formatUsd(m.cost_usd)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="mt-3 text-sm text-slate-500">No model data yet.</p>
              )}
            </div>
          </div>
        </>
      )}
    </>
  );
}
