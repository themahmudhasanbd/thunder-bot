"use client";

import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { Bot, Loader2, Send, Sparkles, X } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { cn } from "@/lib/cn";

type ChatMsg = { role: "user" | "assistant"; content: string };

const STARTERS = [
  "How do I add products?",
  "Why isn't my bot replying?",
  "How do broadcasts work?",
  "আমার AI খরচ কত?",
];

/** Turn /client/... paths into links and **bold** into <strong>. */
function renderRich(text: string): ReactNode[] {
  const parts = text.split(/(\*\*[^*]+\*\*|\/client\/[a-z-]+)/g);
  return parts.map((p, i) => {
    const bold = /^\*\*([^*]+)\*\*$/.exec(p);
    if (bold) {
      return (
        <strong key={i} className="font-semibold">
          {bold[1]}
        </strong>
      );
    }
    if (/^\/client\/[a-z-]+$/.test(p)) {
      return (
        <a
          key={i}
          href={p}
          className="font-medium text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-800"
        >
          {p}
        </a>
      );
    }
    return <span key={i}>{p}</span>;
  });
}

function TypingDots() {
  return (
    <span className="inline-flex items-center gap-1 py-1" aria-label="Agent is typing">
      {[0, 1, 2].map((i) => (
        <span
          key={i}
          className="h-1.5 w-1.5 animate-bounce rounded-full bg-slate-400"
          style={{ animationDelay: `${i * 150}ms` }}
        />
      ))}
    </span>
  );
}

export function SupportAgent() {
  const [open, setOpen] = useState(false);
  const [messages, setMessages] = useState<ChatMsg[]>([]);
  const [input, setInput] = useState("");
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const listRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    listRef.current?.scrollTo({ top: listRef.current.scrollHeight, behavior: "smooth" });
  }, [messages, open, sending]);

  useEffect(() => {
    if (open) inputRef.current?.focus();
  }, [open ]);

  const send = useCallback(
    async (text: string) => {
      const msg = text.trim();
      if (!msg || sending) return;
      setError(null);
      const next = [...messages, { role: "user" as const, content: msg }];
      setMessages(next);
      setInput("");
      setSending(true);
      try {
        const history = next.slice(-11, -1).map((m) => ({ role: m.role, content: m.content }));
        const res = await api<{ reply: string }>("/api/client/support-agent/chat", {
          method: "POST",
          body: JSON.stringify({ message: msg, history }),
        });
        setMessages((prev) => [...prev, { role: "assistant", content: res.reply }]);
      } catch (e) {
        setError(friendlyError(e));
      } finally {
        setSending(false);
      }
    },
    [messages, sending]
  );

  return (
    <>
      {/* Floating launcher */}
      <button
        onClick={() => setOpen((v) => !v)}
        aria-label={open ? "Close support assistant" : "Open support assistant"}
        className={cn(
          "fixed bottom-6 right-6 z-50 flex h-14 w-14 items-center justify-center rounded-full shadow-lg transition-all",
          "bg-brand-700 text-white hover:bg-brand-800 hover:scale-105",
          open && "rotate-90"
        )}
      >
        {open ? <X className="h-6 w-6" /> : <Bot className="h-6 w-6" />}
      </button>

      {open && (
        <div
          role="dialog"
          aria-label="Thunder Bot support assistant"
          className="fixed bottom-24 right-6 z-50 flex h-[min(620px,70vh)] w-[min(400px,calc(100vw-3rem))] flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl"
        >
          {/* Header */}
          <div className="flex items-center gap-3 bg-brand-700 px-4 py-3 text-white">
            <span className="flex h-9 w-9 items-center justify-center rounded-full bg-white/15">
              <Sparkles className="h-5 w-5" />
            </span>
            <div className="min-w-0">
              <p className="text-sm font-semibold">Support Assistant</p>
              <p className="truncate text-xs text-white/70">
                Ask me anything about your Thunder Bot
              </p>
            </div>
          </div>

          {/* Messages */}
          <div ref={listRef} className="flex-1 space-y-3 overflow-y-auto px-4 py-4">
            {messages.length === 0 && (
              <div className="space-y-3">
                <div className="rounded-xl rounded-tl-sm bg-slate-100 px-3.5 py-2.5 text-sm text-slate-700">
                  👋 Hi! I'm your Thunder Bot helper. I can explain any feature,
                  guide you step by step, and answer questions about your store's
                  data. What do you need?
                </div>
                <div className="flex flex-wrap gap-2">
                  {STARTERS.map((s) => (
                    <button
                      key={s}
                      onClick={() => send(s)}
                      disabled={sending}
                      className="rounded-full border border-brand-200 bg-brand-50 px-3 py-1.5 text-xs font-medium text-brand-800 transition-colors hover:bg-brand-100 disabled:opacity-50"
                    >
                      {s}
                    </button>
                  ))}
                </div>
              </div>
            )}
            {messages.map((m, i) => (
              <div
                key={i}
                className={cn("flex", m.role === "user" ? "justify-end" : "justify-start")}
              >
                <div
                  className={cn(
                    "max-w-[85%] whitespace-pre-wrap rounded-xl px-3.5 py-2.5 text-sm leading-relaxed",
                    m.role === "user"
                      ? "rounded-br-sm bg-brand-700 text-white"
                      : "rounded-tl-sm bg-slate-100 text-slate-800"
                  )}
                >
                  {m.role === "assistant" ? renderRich(m.content) : m.content}
                </div>
              </div>
            ))}
            {sending && (
              <div className="flex justify-start">
                <div className="rounded-xl rounded-tl-sm bg-slate-100 px-3.5 py-2.5">
                  <TypingDots />
                </div>
              </div>
            )}
            {error && (
              <p className="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">{error}</p>
            )}
          </div>

          {/* Input */}
          <form
            className="flex items-center gap-2 border-t border-slate-100 p-3"
            onSubmit={(e) => {
              e.preventDefault();
              send(input);
            }}
          >
            <input
              ref={inputRef}
              value={input}
              onChange={(e) => setInput(e.target.value)}
              placeholder="Ask about any feature…"
              maxLength={2000}
              className="min-w-0 flex-1 rounded-full border border-slate-200 bg-slate-50 px-4 py-2.5 text-sm outline-none placeholder:text-slate-400 focus:border-brand-400 focus:bg-white"
            />
            <button
              type="submit"
              disabled={sending || input.trim() === ""}
              aria-label="Send message"
              className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-brand-700 text-white transition-colors hover:bg-brand-800 disabled:opacity-40"
            >
              {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
            </button>
          </form>
        </div>
      )}
    </>
  );
}
