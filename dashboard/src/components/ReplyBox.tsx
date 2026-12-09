"use client";

import { useState } from "react";
import { AlertTriangle, Send } from "lucide-react";
import { api, friendlyError, type ChatMessage } from "@/lib/api";
import { Button } from "./ui/Button";
import { Textarea } from "./ui/Field";
import { Badge } from "./ui/Badge";

interface ReplyBoxProps {
  /** POST endpoint, e.g. `/api/client/conversations/12/reply` */
  postPath: string;
  disabled?: boolean;
  disabledReason?: string;
  placeholder?: string;
  onSent?: (message: ChatMessage) => void;
}

/**
 * Manual reply box for a conversation. The AI normally answers, but a human
 * can jump in here. Backend suppression (e.g. outside the 24h Messenger
 * window) is shown honestly instead of failing silently.
 */
export function ReplyBox({ postPath, disabled = false, disabledReason, placeholder, onSent }: ReplyBoxProps) {
  const [text, setText] = useState("");
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [suppressed, setSuppressed] = useState<string | null>(null);
  const [sent, setSent] = useState(false);

  const send = async (e: React.FormEvent) => {
    e.preventDefault();
    const body = text.trim();
    if (!body || sending || disabled) return;
    setError(null);
    setSuppressed(null);
    setSent(false);
    setSending(true);
    try {
      const res = await api<unknown>(postPath, {
        method: "POST",
        body: JSON.stringify({ text: body }),
      });
      const o = (res ?? {}) as Record<string, unknown>;
      if (o.suppressed) {
        setSuppressed(
          typeof o.reason === "string" && o.reason
            ? o.reason
            : "The message was not sent."
        );
        return;
      }
      const message = (o.message ?? o) as ChatMessage;
      setText("");
      setSent(true);
      onSent?.(message);
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSending(false);
    }
  };

  return (
    <form onSubmit={send} className="rounded-xl border border-slate-200 bg-white p-4">
      <div className="mb-2 flex items-center justify-between">
        <span className="text-sm font-semibold text-slate-900">Reply as human</span>
        <Badge tone="brand" dot>
          Manual
        </Badge>
      </div>
      {suppressed && (
        <div
          className="mb-3 flex items-start gap-2.5 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-inset ring-amber-200"
          role="alert"
        >
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
          <div>
            <p className="font-semibold">Not sent — {suppressed}</p>
            <p className="mt-0.5 text-xs text-amber-700">
              Messenger only allows replies within 24 hours of the customer&rsquo;s last message.
            </p>
          </div>
        </div>
      )}
      {error && (
        <p className="mb-3 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {error}
        </p>
      )}
      {sent && (
        <p className="mb-3 rounded-lg bg-emerald-50 p-3 text-sm font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200" role="status">
          Reply sent.
        </p>
      )}
      <Textarea
        value={text}
        onChange={(e) => setText(e.target.value)}
        placeholder={placeholder ?? "Type a reply to the customer…"}
        disabled={disabled || sending}
        className="min-h-[88px]"
        aria-label="Reply to customer"
      />
      <div className="mt-3 flex items-center justify-between gap-3">
        <p className="text-xs text-slate-500">
          {disabled && disabledReason ? disabledReason : "Sends immediately via Messenger."}
        </p>
        <Button type="submit" size="sm" loading={sending} disabled={disabled || !text.trim()}>
          <Send className="h-3.5 w-3.5" aria-hidden />
          Send reply
        </Button>
      </div>
    </form>
  );
}

interface OptOutControlProps {
  optedOut: boolean;
  busy?: boolean;
  onToggle: (next: boolean) => void;
}

/** Opt-out badge + re-enable / opt-out button for a conversation. */
export function OptOutControl({ optedOut, busy = false, onToggle }: OptOutControlProps) {
  if (optedOut) {
    return (
      <span className="inline-flex items-center gap-2">
        <Badge tone="warning">Opted out</Badge>
        <Button variant="secondary" size="sm" disabled={busy} onClick={() => onToggle(false)}>
          Re-enable
        </Button>
      </span>
    );
  }
  return (
    <Button variant="ghost" size="sm" disabled={busy} onClick={() => onToggle(true)}>
      Opt out
    </Button>
  );
}
