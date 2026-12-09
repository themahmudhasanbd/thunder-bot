"use client";

import { useEffect, useState } from "react";
import { Megaphone, X } from "lucide-react";
import { api } from "@/lib/api";

interface AnnouncementState {
  enabled: boolean;
  message: string;
}

function storageKey(message: string): string {
  let h = 0;
  for (let i = 0; i < message.length; i++) {
    h = (h * 31 + message.charCodeAt(i)) | 0;
  }
  return `tb_ann_dismissed_${h}`;
}

/**
 * Platform-wide announcement banner (set by the admin in Billing → Platform).
 * Rendered in the dashboard layout when the backend exposes it; silently
 * absent when the platform-settings endpoints don't carry it yet.
 */
export function AnnouncementBanner({ role }: { role: "admin" | "client" }) {
  const [state, setState] = useState<AnnouncementState | null>(null);
  const [dismissed, setDismissed] = useState(false);

  useEffect(() => {
    let alive = true;
    (async () => {
      try {
        // Admins read platform settings directly; clients read their own
        // settings payload, which the backend may enrich with the announcement.
        const path =
          role === "admin" ? "/api/admin/platform-settings" : "/api/client/settings";
        const res = await api<unknown>(path);
        if (!alive) return;
        const o = (res ?? {}) as Record<string, unknown>;
        const s = ((o.settings ?? o) as Record<string, unknown>) ?? {};
        const enabled =
          s.announcement_enabled === true || String(s.announcement_enabled ?? "") === "1";
        const message = String(s.announcement_message ?? "").trim();
        if (enabled && message) {
          setState({ enabled, message });
          try {
            setDismissed(window.localStorage.getItem(storageKey(message)) === "1");
          } catch {
            /* noop */
          }
        }
      } catch {
        /* endpoint/keys not exposed yet — no banner */
      }
    })();
    return () => {
      alive = false;
    };
  }, [role]);

  if (!state || dismissed) return null;

  const dismiss = () => {
    try {
      window.localStorage.setItem(storageKey(state.message), "1");
    } catch {
      /* noop */
    }
    setDismissed(true);
  };

  return (
    <div className="bg-brand-800 text-white" role="status">
      <div className="mx-auto flex w-full max-w-6xl items-center gap-3 px-4 py-2.5 sm:px-6">
        <Megaphone className="h-4 w-4 shrink-0 text-brand-200" aria-hidden />
        <p className="flex-1 truncate text-sm font-medium sm:whitespace-normal">{state.message}</p>
        <button
          onClick={dismiss}
          aria-label="Dismiss announcement"
          className="rounded-md p-1 text-brand-200 hover:bg-brand-700 hover:text-white"
        >
          <X className="h-4 w-4" aria-hidden />
        </button>
      </div>
    </div>
  );
}
