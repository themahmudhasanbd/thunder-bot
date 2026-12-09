"use client";

import { useEffect, useRef, useState } from "react";
import { Bot, FlaskConical, Send, User, Wrench } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { normalizePlayground } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { Textarea } from "@/components/ui/Field";
import { ErrorBanner } from "@/components/ErrorBanner";
import { cn } from "@/lib/cn";

interface ChatEntry {
  id: number;
  role: "user" | "assistant";
  text: string;
  tools_used?: string[];
}

const STARTERS = [
  "Do you have anything under ৳2000?",
  "What is your delivery charge?",
  "I want to order — how do I pay?",
];

export default function ClientPlaygroundPage() {
  const [entries, setEntries] = useState<ChatEntry[]>([]);
  const [input, setInput] = useState("");
  const [waiting, setWaiting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const bottomRef = useRef<HTMLDivElement>(null);
  const idRef = useRef(0);
  const nextId = () => ++idRef.current;

  useEffect(() => {
    bottomRef.current?.scrollIntoView({ block: "end" });
  }, [entries.length, waiting]);

  const send = async (raw?: string) => {
    const text = (raw ?? input).trim();
    if (!text || waiting) return;
    setError(null);
    const userEntry: ChatEntry = { id: nextId(), role: "user", text };
    const history = [...entries, userEntry].map((e) => ({ role: e.role, content: e.text }));
    setEntries((es) => [...es, userEntry]);
    setInput("");
    setWaiting(true);
    try {
      const res = await api<unknown>("/api/client/playground/chat", {
        method: "POST",
        body: JSON.stringify({ message: text, history: history.slice(0, -1) }),
      });
      const { reply, tools_used } = normalizePlayground(res);
      setEntries((es) => [
        ...es,
        {
          id: nextId(),
          role: "assistant",
          text: reply || "(the test backend returned an empty reply)",
          tools_used,
        },
      ]);
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setWaiting(false);
    }
  };

  return (
    <>
      <PageHeader
        title="Playground"
        description="Try your assistant exactly as a customer would — before it talks to real people."
      />

      <div className="mb-4 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4" role="note">
        <FlaskConical className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" aria-hidden />
        <div className="text-sm">
          <p className="font-semibold text-amber-900">Test mode</p>
          <p className="mt-0.5 text-amber-800">
            Nothing here reaches Messenger or your customers. Replies may use your live catalog and persona.
          </p>
        </div>
      </div>

      {error && <ErrorBanner message={error} />}

      <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div className="slim-scroll max-h-[55vh] space-y-4 overflow-y-auto p-5">
          {entries.length === 0 && !waiting && (
            <div className="py-8 text-center">
              <p className="text-sm font-medium text-slate-700">Ask something a customer would ask.</p>
              <div className="mt-3 flex flex-wrap justify-center gap-2">
                {STARTERS.map((s) => (
                  <button
                    key={s}
                    onClick={() => send(s)}
                    className="rounded-full border border-slate-200 bg-slate-50 px-3.5 py-1.5 text-sm text-slate-700 hover:border-brand-300 hover:bg-brand-50 hover:text-brand-800"
                  >
                    {s}
                  </button>
                ))}
              </div>
            </div>
          )}

          {entries.map((e) => {
            const isUser = e.role === "user";
            return (
              <div key={e.id} className={cn("flex gap-2.5", isUser ? "justify-end" : "justify-start")}>
                {!isUser && (
                  <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-700 text-white">
                    <Bot className="h-4 w-4" aria-hidden />
                  </span>
                )}
                <div className={cn("max-w-[80%] sm:max-w-[70%]", isUser && "flex flex-col items-end")}>
                  <div
                    className={cn(
                      "rounded-2xl px-4 py-2.5 text-sm leading-relaxed whitespace-pre-wrap break-words",
                      isUser
                        ? "rounded-tr-md bg-brand-700 text-white"
                        : "rounded-tl-md bg-slate-100 text-slate-900"
                    )}
                  >
                    {e.text}
                  </div>
                  {!isUser && e.tools_used && e.tools_used.length > 0 && (
                    <p className="mt-1.5 flex items-center gap-1 text-[11px] text-slate-400">
                      <Wrench className="h-3 w-3" aria-hidden />
                      tools: {e.tools_used.join(", ")}
                    </p>
                  )}
                </div>
                {isUser && (
                  <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-200 text-slate-600">
                    <User className="h-4 w-4" aria-hidden />
                  </span>
                )}
              </div>
            );
          })}

          {waiting && (
            <div className="flex gap-2.5">
              <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-700 text-white">
                <Bot className="h-4 w-4" aria-hidden />
              </span>
              <div className="flex items-center gap-1.5 rounded-2xl rounded-tl-md bg-slate-100 px-4 py-3">
                {[0, 1, 2].map((i) => (
                  <span
                    key={i}
                    className="h-2 w-2 animate-bounce rounded-full bg-slate-400"
                    style={{ animationDelay: `${i * 150}ms` }}
                    aria-hidden
                  />
                ))}
                <span className="sr-only">Assistant is thinking…</span>
              </div>
            </div>
          )}
          <div ref={bottomRef} />
        </div>

        <form
          onSubmit={(e) => {
            e.preventDefault();
            send();
          }}
          className="border-t border-slate-200 p-4"
        >
          <div className="flex items-end gap-2">
            <Textarea
              value={input}
              onChange={(e) => setInput(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === "Enter" && !e.shiftKey) {
                  e.preventDefault();
                  send();
                }
              }}
              placeholder="Type a customer message… (Enter to send)"
              aria-label="Test message"
              className="min-h-[48px] flex-1"
              disabled={waiting}
            />
            <Button type="submit" loading={waiting} disabled={!input.trim()} aria-label="Send test message">
              <Send className="h-4 w-4" aria-hidden />
            </Button>
          </div>
        </form>
      </div>
    </>
  );
}
