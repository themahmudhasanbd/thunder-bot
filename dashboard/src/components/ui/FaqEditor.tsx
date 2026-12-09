"use client";

import { useMemo, useState } from "react";
import { MessageCircleQuestion, Plus, Trash2 } from "lucide-react";
import { Button } from "./Button";
import { Input, Textarea } from "./Field";

interface FaqRow {
  q: string;
  a: string;
}

/** Canonical knowledge_base shape: array of { question, answer }. */
export interface FaqItem {
  question: string;
  answer: string;
}

function normalize(value: unknown): FaqRow[] {
  if (Array.isArray(value)) {
    return value
      .filter((v) => v && typeof v === "object")
      .map((v) => {
        const o = v as Record<string, unknown>;
        return {
          q: String(o.question ?? o.q ?? o.title ?? ""),
          a: String(o.answer ?? o.a ?? o.body ?? ""),
        };
      })
      .filter((r) => r.q || r.a);
  }
  if (value && typeof value === "object") {
    return Object.entries(value as Record<string, unknown>).map(([q, a]) => ({
      q,
      a: typeof a === "string" ? a : JSON.stringify(a ?? ""),
    }));
  }
  return [];
}

/**
 * Normalize any knowledge_base shape (array of Q/A or legacy object map)
 * into the canonical array of { question, answer }.
 */
export function normalizeFaqs(value: unknown): FaqItem[] {
  return normalize(value).map((r) => ({ question: r.q, answer: r.a }));
}

/**
 * FAQ editor for the bot knowledge base.
 * Accepts whatever shape the API returns (array of Q/A or legacy object map)
 * and always emits the canonical Array<{ question, answer }> on change.
 */
export function FaqEditor({
  value,
  onChange,
}: {
  value: unknown;
  onChange: (faqs: FaqItem[]) => void;
}) {
  const [rows, setRows] = useState<FaqRow[]>(() => normalize(value));
  // Re-sync if the parent loads a new value (e.g. after fetch completes).
  const [synced, setSynced] = useState(false);
  useMemo(() => {
    if (!synced && value !== undefined) {
      const n = normalize(value);
      if (n.length > 0) {
        setRows(n);
        setSynced(true);
      }
    }
  }, [value, synced]);

  const emit = (next: FaqRow[]) => {
    setRows(next);
    onChange(
      next
        .filter((r) => r.q.trim())
        .map((r) => ({ question: r.q.trim(), answer: r.a }))
    );
  };

  const update = (i: number, patch: Partial<FaqRow>) => {
    const next = rows.map((r, j) => (j === i ? { ...r, ...patch } : r));
    emit(next);
  };

  return (
    <div className="space-y-3">
      {rows.length === 0 && (
        <div className="flex items-center gap-3 rounded-lg border border-dashed border-slate-300 bg-slate-50 px-4 py-5 text-sm text-slate-500">
          <MessageCircleQuestion className="h-5 w-5 shrink-0 text-slate-400" aria-hidden />
          No FAQs yet. Add the questions customers ask most — the AI answers them automatically.
        </div>
      )}
      {rows.map((r, i) => (
        <div key={i} className="rounded-xl border border-slate-200 bg-white p-4">
          <div className="flex items-start justify-between gap-2">
            <span className="text-xs font-semibold uppercase tracking-wider text-slate-400">
              Question {i + 1}
            </span>
            <button
              type="button"
              onClick={() => emit(rows.filter((_, j) => j !== i))}
              aria-label={`Remove question ${i + 1}`}
              className="rounded-md p-1 text-slate-400 hover:bg-red-50 hover:text-red-600"
            >
              <Trash2 className="h-4 w-4" />
            </button>
          </div>
          <Input
            value={r.q}
            onChange={(e) => update(i, { q: e.target.value })}
            placeholder="e.g. Do you offer cash on delivery?"
            className="mt-2"
          />
          <Textarea
            value={r.a}
            onChange={(e) => update(i, { a: e.target.value })}
            placeholder="The answer the AI should give…"
            className="mt-2 min-h-[72px]"
          />
        </div>
      ))}
      <Button type="button" variant="secondary" size="sm" onClick={() => emit([...rows, { q: "", a: "" }])}>
        <Plus className="h-4 w-4" aria-hidden />
        Add question
      </Button>
    </div>
  );
}
