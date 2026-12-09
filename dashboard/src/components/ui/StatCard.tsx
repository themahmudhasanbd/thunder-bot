import Link from "next/link";
import { TrendingDown, TrendingUp, Minus, type LucideIcon } from "lucide-react";
import { cn } from "@/lib/cn";

interface StatCardProps {
  label: string;
  value: string;
  icon: LucideIcon;
  delta?: string;
  deltaTone?: "up" | "down" | "flat";
  hint?: string;
  href?: string;
}

/**
 * KPI tile: icon + label row, big number, optional delta line.
 * A "good" delta is rendered green, a "bad" one red; caller decides tone.
 */
export function StatCard({ label, value, icon: Icon, delta, deltaTone = "flat", hint, href }: StatCardProps) {
  const DeltaIcon = deltaTone === "up" ? TrendingUp : deltaTone === "down" ? TrendingDown : Minus;
  const deltaClass =
    deltaTone === "up" ? "text-emerald-700" : deltaTone === "down" ? "text-red-600" : "text-slate-500";

  const body = (
    <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-5">
      <div className="flex items-center justify-between">
        <span className="text-sm font-medium text-slate-500">{label}</span>
        <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-100">
          <Icon className="h-4.5 w-4.5" aria-hidden />
        </span>
      </div>
      <div className="text-3xl font-semibold tracking-tight text-slate-900">{value}</div>
      {(delta || hint) && (
        <div className="flex items-center gap-1.5 text-xs">
          {delta && (
            <span className={cn("inline-flex items-center gap-1 font-medium", deltaClass)}>
              <DeltaIcon className="h-3.5 w-3.5" aria-hidden />
              {delta}
            </span>
          )}
          {hint && <span className="text-slate-500">{hint}</span>}
        </div>
      )}
    </div>
  );

  if (href) {
    return (
      <Link href={href} className="block rounded-xl transition-shadow hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
        {body}
      </Link>
    );
  }
  return body;
}
