"use client";

import { useCallback, useEffect, useState } from "react";
import { useParams } from "next/navigation";
import Link from "next/link";
import { ArrowLeft, MessagesSquare } from "lucide-react";
import {api, friendlyError, displayName, type ChatMessage, type Conversation, type ConversationDetail} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { Badge, statusTone } from "@/components/ui/Badge";
import { ConversationThread } from "@/components/ConversationThread";
import { ReplyBox, OptOutControl } from "@/components/ReplyBox";
import { ErrorBanner } from "@/components/ErrorBanner";
import { EmptyState } from "@/components/ui/EmptyState";
import { LoadingPanel } from "@/components/ui/Spinner";

export default function ClientConversationDetailPage() {
  const params = useParams();
  const id = String(params.id);

  const [conversation, setConversation] = useState<Conversation | null>(null);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [optOutBusy, setOptOutBusy] = useState(false);
  const [optOutError, setOptOutError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<ConversationDetail | ChatMessage[]>(`/api/client/conversations/${id}`);
      if (Array.isArray(res)) {
        setMessages(res);
      } else {
        setConversation(res.conversation);
        setMessages(Array.isArray(res.messages) ? res.messages : []);
      }
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => {
    load();
  }, [load]);

  const toggleOptOut = async (next: boolean) => {
    setOptOutBusy(true);
    setOptOutError(null);
    try {
      await api(`/api/client/conversations/${id}`, {
        method: "PUT",
        body: JSON.stringify({ opted_out: next }),
      });
      setConversation((c) => (c ? { ...c, opted_out: next } : c));
    } catch (e) {
      setOptOutError(friendlyError(e));
    } finally {
      setOptOutBusy(false);
    }
  };

  if (loading) return <LoadingPanel label="Loading conversation…" />;

  const optedOut = Boolean(conversation?.opted_out);

  return (
    <>
      <Link
        href="/client/conversations"
        className="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
      >
        <ArrowLeft className="h-4 w-4" aria-hidden />
        Conversations
      </Link>

      <PageHeader
        title={conversation ? displayName(conversation.customer_name, "Conversation") : "Conversation"}
        description={conversation?.created_at ? formatDateInTz(conversation.created_at) : undefined}
        actions={
          <div className="flex items-center gap-2">
            {conversation?.status ? (
              <Badge tone={statusTone(String(conversation.status))}>{String(conversation.status)}</Badge>
            ) : null}
            {conversation && (conversation.referral_ref || conversation.referral_source) ? (
              <Badge
                tone="info"
                title={`Arrived via ${String(conversation.referral_source ?? "link")}${
                  conversation.referral_ref ? ` (ref: ${String(conversation.referral_ref)})` : ""
                }`}
              >
                {conversation.referral_source === "ADS" ? "Ad" : "Referral"}
                {conversation.referral_ref ? `: ${String(conversation.referral_ref)}` : ""}
              </Badge>
            ) : null}
            {conversation && (
              <OptOutControl optedOut={optedOut} busy={optOutBusy} onToggle={toggleOptOut} />
            )}
          </div>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}
      {optOutError && (
        <p className="mb-6 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {optOutError}
        </p>
      )}

      {!error && messages.length === 0 ? (
        <div className="rounded-xl border border-slate-200 bg-white">
          <EmptyState
            icon={MessagesSquare}
            title="No messages yet"
            description="Messages in this conversation will appear here."
          />
        </div>
      ) : (
        <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
          <div className="border-b border-slate-200 bg-slate-50/60 px-5 py-3 text-xs font-semibold uppercase tracking-wider text-slate-500">
            {messages.length} message{messages.length === 1 ? "" : "s"}
          </div>
          <div className="max-h-[60vh]">
            <ConversationThread messages={messages} />
          </div>
        </div>
      )}

      {!error && (
        <div className="mt-4">
          <ReplyBox
            postPath={`/api/client/conversations/${id}/reply`}
            disabled={optedOut}
            disabledReason="This customer opted out — re-enable them to reply."
            onSent={(m) => setMessages((ms) => [...ms, m])}
          />
        </div>
      )}
    </>
  );
}
