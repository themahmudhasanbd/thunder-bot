"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Database, HandHelping, MessagesSquare, MessageSquareText } from "lucide-react";
import {api, unwrap, friendlyError, displayName, type ClientOverview, type Conversation} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { unwrapKey, type OnboardingStep } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { StatCard } from "@/components/ui/StatCard";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { ErrorBanner } from "@/components/ErrorBanner";
import { OnboardingChecklist } from "@/components/OnboardingChecklist";
import { useAuth } from "@/lib/auth";

export default function ClientOverviewPage() {
  const { user } = useAuth();
  const [overview, setOverview] = useState<ClientOverview | null>(null);
  const [recent, setRecent] = useState<Conversation[]>([]);
  const [steps, setSteps] = useState<OnboardingStep[] | null>(null);
  const [stepsLoading, setStepsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [ov, convos] = await Promise.all([
        api<ClientOverview>("/api/client/overview"),
        api<unknown>("/api/client/conversations"),
      ]);
      setOverview(ov);
      setRecent(unwrap<Conversation>(convos).slice(0, 8));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, []);

  const loadSteps = useCallback(async () => {
    setStepsLoading(true);
    try {
      const res = await api<unknown>("/api/client/onboarding");
      const list = unwrapKey<OnboardingStep>((res as { steps?: unknown }).steps ?? res, ["steps"]);
      setSteps(
        list.map((s) => ({
          key: String(s.key ?? ""),
          label: String(s.label ?? s.key ?? "Step"),
          done: Boolean(s.done),
        }))
      );
    } catch {
      // Onboarding is advisory — never block the overview if the endpoint is missing.
      setSteps(null);
    } finally {
      setStepsLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    loadSteps();
  }, [loadSteps]);

  const num = (n: unknown) => (typeof n === "number" ? String(n) : "—");
  const source = overview?.product_source;
  const sourceLabel = source ? displayName(source.name, displayName(source.type, "—")) : "—";

  return (
    <>
      <OnboardingChecklist steps={steps} loading={stepsLoading} />

      <PageHeader
        title={`Welcome back${user ? `, ${user.name.split(" ")[0]}` : ""}`}
        description="Here's how your Messenger assistant is doing."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Conversations" value={num(overview?.conversations_count)} icon={MessagesSquare} href="/client/conversations" />
        <StatCard label="Messages handled" value={num(overview?.messages_count)} icon={MessageSquareText} />
        <StatCard label="Handoffs" value={num(overview?.handoffs_count)} icon={HandHelping} hint="escalated to you" href="/client/handoffs" />
        <StatCard label="Product source" value={sourceLabel} icon={Database} href="/client/product-source" hint={source?.type ? `via ${source.type}` : undefined} />
      </div>

      <div className="mt-8">
        <div className="mb-3 flex items-center justify-between">
          <h2 className="text-base font-semibold text-slate-900">Recent conversations</h2>
          <Link href="/client/conversations" className="text-sm font-medium text-brand-700 hover:text-brand-800">
            View all
          </Link>
        </div>
        <DataTable<Conversation>
          loading={loading}
          rows={recent}
          rowKey={(r) => r.id}
          onRowClick={(r) => (window.location.href = `/client/conversations/${r.id}`)}
          emptyTitle="No conversations yet"
          emptyDescription="When customers message your Facebook Page, Thunder Bot replies instantly and the chats appear here."
          columns={[
            {
              key: "customer",
              header: "Customer",
              render: (r) => <span className="font-medium text-slate-900">{displayName(r.customer_name, "Unknown")}</span>,
            },
            {
              key: "status",
              header: "Status",
              render: (r) => <Badge tone={statusTone(String(r.status ?? "open"))}>{String(r.status ?? "open")}</Badge>,
            },
            { key: "messages", header: "Messages", render: (r) => String(r.messages_count ?? "—") },
            {
              key: "last",
              header: "Last activity",
              render: (r) => <span className="text-slate-500">{formatDateInTz(r.last_message_at ?? r.created_at)}</span>,
            },
          ]}
        />
      </div>
    </>
  );
}
