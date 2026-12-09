import type { HTMLAttributes } from "react";
import { cn } from "@/lib/cn";

type Tone = "neutral" | "brand" | "success" | "warning" | "danger" | "info";

const tones: Record<Tone, string> = {
  neutral: "bg-slate-100 text-slate-700 ring-slate-200",
  brand: "bg-brand-50 text-brand-800 ring-brand-200",
  success: "bg-emerald-50 text-emerald-800 ring-emerald-200",
  warning: "bg-amber-50 text-amber-800 ring-amber-200",
  danger: "bg-red-50 text-red-800 ring-red-200",
  info: "bg-sky-50 text-sky-800 ring-sky-200",
};

interface BadgeProps extends HTMLAttributes<HTMLSpanElement> {
  tone?: Tone;
  dot?: boolean;
}

export function Badge({ tone = "neutral", dot = false, className, children, ...rest }: BadgeProps) {
  return (
    <span
      {...rest}
      className={cn(
        "inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset whitespace-nowrap",
        tones[tone],
        className
      )}
    >
      {dot && <span className="h-1.5 w-1.5 rounded-full bg-current" aria-hidden />}
      {children}
    </span>
  );
}

/** Map a free-form status string to a badge tone. */
export function statusTone(status?: string): Tone {
  const s = (status ?? "").toLowerCase();
  if (["active", "connected", "open", "resolved", "approved", "online", "published", "delivered"].includes(s)) return "success";
  if (["pending", "attention", "needs_attention", "paused"].includes(s)) return "warning";
  if (["failed", "error", "blocked", "closed", "rejected", "disabled", "cancelled"].includes(s)) return "danger";
  if (["bot", "ai", "automatic", "preparing"].includes(s)) return "brand";
  if (["confirmed", "shipped"].includes(s)) return "info";
  return "neutral";
}
