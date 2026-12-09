"use client";

import { useState } from "react";
import Link from "next/link";
import { ArrowRight, CheckCircle2, ChevronDown, ListChecks } from "lucide-react";
import { cn } from "@/lib/cn";
import { stepHref, type OnboardingStep } from "@/lib/domain";
import { LoadingPanel } from "./ui/Spinner";

interface OnboardingChecklistProps {
  steps: OnboardingStep[] | null;
  loading?: boolean;
}

/**
 * Setup checklist card for the client overview. Hidden entirely when the
 * backend is unreachable (it must never block the overview); collapses to
 * a quiet "Setup complete" line once every step is done.
 */
export function OnboardingChecklist({ steps, loading = false }: OnboardingChecklistProps) {
  const [expanded, setExpanded] = useState(false);

  if (loading) {
    return (
      <div className="mb-6 rounded-xl border border-slate-200 bg-white">
        <LoadingPanel label="Checking setup…" />
      </div>
    );
  }
  if (!steps || steps.length === 0) return null;

  const done = steps.filter((s) => s.done).length;
  const allDone = done === steps.length;

  if (allDone && !expanded) {
    return (
      <button
        onClick={() => setExpanded(true)}
        className="mb-6 flex w-full items-center gap-2.5 rounded-xl border border-emerald-200 bg-emerald-50/60 px-4 py-3 text-left text-sm text-emerald-900 hover:bg-emerald-50"
      >
        <CheckCircle2 className="h-5 w-5 shrink-0 text-emerald-600" aria-hidden />
        <span className="font-medium">Setup complete — your assistant is ready.</span>
        <ChevronDown className="ml-auto h-4 w-4 text-emerald-700" aria-hidden />
      </button>
    );
  }

  return (
    <div className="mb-6 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
      <div className="flex items-start justify-between gap-4">
        <div className="flex items-center gap-3">
          <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-100">
            <ListChecks className="h-5 w-5" aria-hidden />
          </span>
          <div>
            <h2 className="text-base font-semibold text-slate-900">Get your assistant live</h2>
            <p className="text-sm text-slate-500">
              {allDone ? "Everything is done." : `${done} of ${steps.length} steps complete.`}
            </p>
          </div>
        </div>
        {allDone && (
          <button
            onClick={() => setExpanded(false)}
            className="text-sm font-medium text-slate-500 hover:text-slate-700"
          >
            Hide
          </button>
        )}
      </div>

      <div className="mt-4 h-1.5 overflow-hidden rounded-full bg-slate-100">
        <div
          className="h-full rounded-full bg-brand-600 transition-all"
          style={{ width: `${Math.round((done / steps.length) * 100)}%` }}
        />
      </div>

      <ol className="mt-4 divide-y divide-slate-100">
        {steps.map((s, i) => (
          <li key={s.key || i} className="flex items-center gap-3 py-2.5">
            <span
              className={cn(
                "flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold",
                s.done ? "bg-emerald-100 text-emerald-700" : "bg-slate-100 text-slate-500"
              )}
            >
              {s.done ? <CheckCircle2 className="h-4 w-4" aria-hidden /> : i + 1}
            </span>
            <span className={cn("flex-1 text-sm", s.done ? "text-slate-400 line-through" : "text-slate-800 font-medium")}>
              {s.label}
            </span>
            {!s.done && (
              <Link
                href={stepHref(s.key)}
                className="inline-flex items-center gap-1 text-sm font-medium text-brand-700 hover:text-brand-800"
              >
                Go
                <ArrowRight className="h-3.5 w-3.5" aria-hidden />
              </Link>
            )}
          </li>
        ))}
      </ol>
    </div>
  );
}
