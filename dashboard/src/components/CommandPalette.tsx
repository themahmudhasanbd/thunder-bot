"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import { CornerDownLeft, Search } from "lucide-react";
import type { NavItem } from "./AppShell";
import { cn } from "@/lib/cn";

interface CommandPaletteProps {
  open: boolean;
  onClose: () => void;
  nav: NavItem[];
  /** "/client" or "/admin" — jump targets are built from this. */
  base: string;
}

interface Action {
  id: string;
  label: string;
  hint?: string;
  run: () => void;
}

function parseQuickActions(q: string, base: string, router: ReturnType<typeof useRouter>): Action[] {
  const actions: Action[] = [];
  const t = q.trim().toLowerCase();
  if (!t) return actions;

  const orderMatch = t.match(/^(?:order|#)?\s*#?(\d+)$/);
  if (orderMatch) {
    const id = orderMatch[1];
    actions.push({
      id: `order-${id}`,
      label: `Open order #${id}`,
      hint: "Orders",
      run: () => router.push(`${base}/orders?order=${id}`),
    });
    actions.push({
      id: `conv-${id}`,
      label: `Open conversation #${id}`,
      hint: "Conversations",
      run: () => router.push(`${base}/conversations/${id}`),
    });
    return actions;
  }
  const convMatch = t.match(/^(?:conv|conversation|chat)\s*#?(\d+)$/);
  if (convMatch) {
    const id = convMatch[1];
    actions.push({
      id: `conv-${id}`,
      label: `Open conversation #${id}`,
      hint: "Conversations",
      run: () => router.push(`${base}/conversations/${id}`),
    });
    return actions;
  }
  if (t.length >= 2) {
    actions.push({
      id: `search-orders-${t}`,
      label: `Search orders for “${q.trim()}”`,
      hint: "Orders",
      run: () => router.push(`${base}/orders?search=${encodeURIComponent(q.trim())}`),
    });
    actions.push({
      id: `search-convs-${t}`,
      label: `Search conversations for “${q.trim()}”`,
      hint: "Conversations",
      run: () => router.push(`${base}/conversations?search=${encodeURIComponent(q.trim())}`),
    });
  }
  return actions;
}

export function CommandPalette({ open, onClose, nav, base }: CommandPaletteProps) {
  const router = useRouter();
  const [query, setQuery] = useState("");
  const [active, setActive] = useState(0);
  const inputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (open) {
      setQuery("");
      setActive(0);
      const t = setTimeout(() => inputRef.current?.focus(), 30);
      return () => clearTimeout(t);
    }
  }, [open ]);

  const items: Action[] = useMemo(() => {
    const q = query.trim().toLowerCase();
    const pageActions: Action[] = nav
      .filter((n) => !q || n.label.toLowerCase().includes(q))
      .map((n) => ({
        id: `page-${n.href}`,
        label: `Go to ${n.label}`,
        hint: "Page",
        run: () => router.push(n.href),
      }));
    const quick = parseQuickActions(query, base, router);
    return [...quick, ...pageActions];
  }, [query, nav, base, router]);

  useEffect(() => {
    setActive(0);
  }, [query]);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") {
        onClose();
      } else if (e.key === "ArrowDown") {
        e.preventDefault();
        setActive((a) => Math.min(a + 1, items.length - 1));
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        setActive((a) => Math.max(a - 1, 0));
      } else if (e.key === "Enter") {
        const item = items[active];
        if (item) {
          onClose();
          item.run();
        }
      }
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [open, onClose, items, active]);

  if (!open) return null;

  return (
    <div className="fixed inset-0 z-[90] flex items-start justify-center px-4 pt-[12vh]" role="dialog" aria-modal="true" aria-label="Quick navigation">
      <div className="absolute inset-0 bg-slate-950/40" onClick={onClose} />
      <div className="relative w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200" style={{ animation: "pop-in 150ms ease-out" }}>
        <div className="flex items-center gap-2 border-b border-slate-100 px-4">
          <Search className="h-4 w-4 shrink-0 text-slate-400" aria-hidden />
          <input
            ref={inputRef}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Jump to a page, order #123, conversation…"
            aria-label="Quick navigation search"
            className="h-12 w-full bg-transparent text-sm text-slate-900 placeholder:text-slate-400 focus:outline-none"
          />
          <kbd className="hidden shrink-0 rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5 font-mono text-[10px] text-slate-500 sm:block">
            esc
          </kbd>
        </div>
        <div className="max-h-80 overflow-y-auto p-2">
          {items.length === 0 ? (
            <p className="px-3 py-6 text-center text-sm text-slate-500">
              Nothing matches “{query}”. Try an order number or a page name.
            </p>
          ) : (
            items.map((item, i) => (
              <button
                key={item.id}
                onClick={() => {
                  onClose();
                  item.run();
                }}
                onMouseEnter={() => setActive(i)}
                className={cn(
                  "flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm",
                  i === active ? "bg-brand-50 text-brand-900" : "text-slate-700"
                )}
              >
                <span className="flex-1 truncate font-medium">{item.label}</span>
                {item.hint && (
                  <span className="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-500">
                    {item.hint}
                  </span>
                )}
                {i === active && <CornerDownLeft className="h-3.5 w-3.5 shrink-0 text-slate-400" aria-hidden />}
              </button>
            ))
          )}
        </div>
        <div className="border-t border-slate-100 px-4 py-2">
          <p className="text-[11px] text-slate-400">
            Type a number to jump to an order or conversation · type text to search them
          </p>
        </div>
      </div>
    </div>
  );
}
