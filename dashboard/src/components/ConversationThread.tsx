"use client";

import { useEffect, useRef } from "react";
import { Bot, Headset, User } from "lucide-react";
import { cn } from "@/lib/cn";
import {messageSender, messageText, type ChatMessage} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";

/**
 * Message thread: customer bubbles left, bot/assistant right, newest last.
 * Auto-scrolls to the latest message.
 */
export function ConversationThread({ messages }: { messages: ChatMessage[] }) {
  const bottomRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    bottomRef.current?.scrollIntoView({ block: "end" });
  }, [messages.length]);

  return (
    <div className="slim-scroll space-y-4 overflow-y-auto p-5">
      {messages.map((m) => {
        const sender = messageSender(m);
        const isCustomer = sender === "customer";
        const Icon = sender === "bot" ? Bot : sender === "agent" ? Headset : User;
        return (
          <div key={m.id} className={cn("flex gap-2.5", isCustomer ? "justify-start" : "justify-end")}>
            {isCustomer && (
              <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-200 text-slate-600">
                <Icon className="h-4 w-4" aria-hidden />
              </span>
            )}
            <div className={cn("max-w-[75%] sm:max-w-[65%]", !isCustomer && "flex flex-col items-end")}>
              <div
                className={cn(
                  "rounded-2xl px-4 py-2.5 text-sm leading-relaxed whitespace-pre-wrap break-words",
                  isCustomer
                    ? "rounded-tl-md bg-slate-100 text-slate-900"
                    : sender === "bot"
                      ? "rounded-tr-md bg-brand-700 text-white"
                      : "rounded-tr-md bg-amber-100 text-amber-900 ring-1 ring-inset ring-amber-200"
                )}
              >
                {typeof m.image_url === "string" && m.image_url ? (
                  <a href={m.image_url} target="_blank" rel="noreferrer" className="mb-2 block">
                    {/* eslint-disable-next-line @next/next/no-img-element */}
                    <img
                      src={m.image_url}
                      alt="Customer photo"
                      className="max-h-64 max-w-full rounded-xl object-cover"
                      loading="lazy"
                    />
                  </a>
                ) : null}
                {messageText(m) || (!m.image_url && <span className="italic opacity-60">(empty message)</span>)}
              </div>
              <span className="mt-1 block text-[11px] text-slate-400">{formatDateInTz(m.created_at)}</span>
            </div>
            {!isCustomer && (
              <span
                className={cn(
                  "flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-white",
                  sender === "bot" ? "bg-brand-700" : "bg-amber-500"
                )}
              >
                <Icon className="h-4 w-4" aria-hidden />
              </span>
            )}
          </div>
        );
      })}
      <div ref={bottomRef} />
    </div>
  );
}
