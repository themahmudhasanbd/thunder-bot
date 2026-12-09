"use client";

import { Suspense, useCallback, useEffect, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { CheckCircle2, Globe, MessageSquareText, PlugZap, Trash2, Wrench } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import {
  normalizeProfile,
  pageDisplayName,
  unwrapKey,
  type IceBreakerEntry,
  type MenuEntry,
  type MessengerProfile,
  type PageConnection,
} from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { Field, Input } from "@/components/ui/Field";
import { Badge } from "@/components/ui/Badge";
import { Switch } from "@/components/ui/Switch";
import { Sheet } from "@/components/ui/Sheet";
import { ConfirmDelete } from "@/components/ui/Modal";
import { EmptyState } from "@/components/ui/EmptyState";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";

/* ------------------------------------------------------------------ */
/* Messenger profile editor                                            */
/* ------------------------------------------------------------------ */

function ProfileEditor({ page, onClose }: { page: PageConnection; onClose: () => void }) {
  const [profile, setProfile] = useState<MessengerProfile | null>(null);
  const [menu, setMenu] = useState<MenuEntry[]>([]);
  const [breakers, setBreakers] = useState<IceBreakerEntry[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    let alive = true;
    (async () => {
      setLoading(true);
      setError(null);
      try {
        const res = await api<unknown>(`/api/client/pages/${page.id}/profile`);
        if (!alive) return;
        const p = normalizeProfile(res);
        setProfile(p);
        setMenu(p.persistent_menu ?? []);
        setBreakers(p.ice_breakers ?? []);
      } catch (e) {
        if (alive) setError(friendlyError(e));
      } finally {
        if (alive) setLoading(false);
      }
    })();
    return () => {
      alive = false;
    };
  }, [page.id]);

  const updateMenu = (i: number, patch: Partial<MenuEntry>) =>
    setMenu((m) => m.map((e, j) => (j === i ? { ...e, ...patch } : e)));

  const updateBreaker = (i: number, patch: Partial<IceBreakerEntry>) =>
    setBreakers((b) => b.map((e, j) => (j === i ? { ...e, ...patch } : e)));

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setSaved(false);
    setSaving(true);
    try {
      await api(`/api/client/pages/${page.id}/profile`, {
        method: "PUT",
        body: JSON.stringify({
          ice_breakers: breakers
            .map((b) => ({ question: b.question.trim(), payload: b.payload.trim() }))
            .filter((b) => b.question),
          get_started: (profile?.get_started ?? "").trim(),
          persistent_menu: menu
            .map((m) => ({ title: m.title.trim(), payload: m.payload.trim() }))
            .filter((m) => m.title),
        }),
      });
      setSaved(true);
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  if (loading) return <LoadingPanel label="Loading Messenger profile…" />;
  if (error && !profile) {
    return (
      <div>
        <ErrorBanner message={error} onRetry={onClose} />
      </div>
    );
  }

  return (
    <form onSubmit={save} className="space-y-5">
      {saved && (
        <div
          className="flex items-center gap-2.5 rounded-xl bg-emerald-50 p-4 text-sm font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200"
          role="status"
        >
          <CheckCircle2 className="h-5 w-5" aria-hidden />
          Profile saved — Messenger will pick it up shortly.
        </div>
      )}
      {error && (
        <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {error}
        </p>
      )}

      <div>
        <span className="mb-1.5 block text-sm font-medium text-slate-700">Ice breakers</span>
        <p className="mb-3 text-xs text-slate-500">
          Conversation starters shown when someone opens the chat (max 4).
        </p>
        <div className="space-y-2">
          {breakers.map((b, i) => (
            <div key={i} className="flex items-start gap-2">
              <Input
                value={b.question}
                onChange={(e) => updateBreaker(i, { question: e.target.value })}
                placeholder="Question"
                aria-label={`Ice breaker ${i + 1} question`}
              />
              <Input
                value={b.payload}
                onChange={(e) => updateBreaker(i, { payload: e.target.value })}
                placeholder="PAYLOAD"
                aria-label={`Ice breaker ${i + 1} payload`}
                spellCheck={false}
              />
              <button
                type="button"
                onClick={() => setBreakers((bb) => bb.filter((_, j) => j !== i))}
                aria-label={`Remove ice breaker ${i + 1}`}
                className="mt-1 rounded-lg p-2 text-slate-400 hover:bg-red-50 hover:text-red-600"
              >
                <Trash2 className="h-4 w-4" />
              </button>
            </div>
          ))}
        </div>
        {breakers.length < 4 && (
          <Button
            type="button"
            variant="secondary"
            size="sm"
            className="mt-2"
            onClick={() => setBreakers((b) => [...b, { question: "", payload: "" }])}
          >
            Add ice breaker
          </Button>
        )}
      </div>

      <Field
        label="Get started payload"
        hint="Optional. Sent to your backend when someone taps Get Started."
      >
        <Input
          value={profile?.get_started ?? ""}
          onChange={(e) => setProfile((p) => ({ ...(p ?? {}), get_started: e.target.value }))}
          placeholder="GET_STARTED"
          spellCheck={false}
        />
      </Field>

      <div>
        <span className="mb-1.5 block text-sm font-medium text-slate-700">Persistent menu</span>
        <p className="mb-3 text-xs text-slate-500">
          Quick links pinned in the chat composer (e.g. “Track order” → TRACK_ORDER).
        </p>
        <div className="space-y-2">
          {menu.map((m, i) => (
            <div key={i} className="flex items-start gap-2">
              <Input
                value={m.title}
                onChange={(e) => updateMenu(i, { title: e.target.value })}
                placeholder="Title"
                aria-label={`Menu item ${i + 1} title`}
              />
              <Input
                value={m.payload}
                onChange={(e) => updateMenu(i, { payload: e.target.value })}
                placeholder="PAYLOAD"
                aria-label={`Menu item ${i + 1} payload`}
                spellCheck={false}
              />
              <button
                type="button"
                onClick={() => setMenu((mm) => mm.filter((_, j) => j !== i))}
                aria-label={`Remove menu item ${i + 1}`}
                className="mt-1 rounded-lg p-2 text-slate-400 hover:bg-red-50 hover:text-red-600"
              >
                <Trash2 className="h-4 w-4" />
              </button>
            </div>
          ))}
        </div>
        {menu.length < 4 && (
          <Button
            type="button"
            variant="secondary"
            size="sm"
            className="mt-2"
            onClick={() => setMenu((m) => [...m, { title: "", payload: "" }])}
          >
            Add menu item
          </Button>
        )}
      </div>

      <div className="flex justify-end gap-2 pt-1">
        <Button type="button" variant="secondary" onClick={onClose}>
          Close
        </Button>
        <Button type="submit" loading={saving}>
          Save profile
        </Button>
      </div>
    </form>
  );
}

/* ------------------------------------------------------------------ */
/* Page                                                                */
/* ------------------------------------------------------------------ */

function PagesInner() {
  const toast = useToast();
  const router = useRouter();
  const searchParams = useSearchParams();
  const connectToken = searchParams.get("connect");

  const [pages, setPages] = useState<PageConnection[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [connecting, setConnecting] = useState(false);
  const [profilePage, setProfilePage] = useState<PageConnection | null>(null);
  const [unlinking, setUnlinking] = useState<PageConnection | null>(null);
  const [rowError, setRowError] = useState<string | null>(null);
  const [repairing, setRepairing] = useState<number | null>(null);

  // OAuth return: ?connect=TOKEN → pick which page to claim
  const [pendingPages, setPendingPages] = useState<PageConnection[] | null>(null);
  const [pendingLoading, setPendingLoading] = useState(false);
  const [pendingError, setPendingError] = useState<string | null>(null);
  const [selectedPageId, setSelectedPageId] = useState("");
  const [claiming, setClaiming] = useState(false);
  const [claimed, setClaimed] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/client/pages");
      setPages(unwrapKey<PageConnection>(res, ["pages"]));
    } catch (e) {
      setError(friendlyError(e));
      setPages([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!connectToken || claimed) return;
    let alive = true;
    (async () => {
      setPendingLoading(true);
      setPendingError(null);
      try {
        const res = await api<unknown>(
          `/api/client/pages/pending?connect_token=${encodeURIComponent(connectToken)}`
        );
        if (!alive) return;
        const list = unwrapKey<PageConnection>(res, ["pages"]);
        setPendingPages(list);
        if (list.length === 1 && list[0].page_id) setSelectedPageId(String(list[0].page_id));
      } catch (e) {
        if (alive) setPendingError(friendlyError(e));
      } finally {
        if (alive) setPendingLoading(false);
      }
    })();
    return () => {
      alive = false;
    };
  }, [connectToken, claimed]);

  const startConnect = async () => {
    setConnecting(true);
    setRowError(null);
    try {
      const res = await api<{ authorize_url?: string }>("/api/client/pages/connect");
      const url = res.authorize_url;
      if (!url) throw new Error("The backend did not return a Globe authorize URL.");
      window.open(url, "_blank", "noopener,noreferrer");
    } catch (e) {
      setRowError(friendlyError(e));
    } finally {
      setConnecting(false);
    }
  };

  const claim = async () => {
    if (!connectToken || !selectedPageId) return;
    setClaiming(true);
    setPendingError(null);
    try {
      await api("/api/client/pages", {
        method: "POST",
        body: JSON.stringify({ page_id: selectedPageId, connect_token: connectToken }),
      });
      setClaimed(true);
      toast.success("Page connected. Thunder Bot will start answering its Messenger now.");
      router.replace("/client/pages");
      await load();
    } catch (e) {
      setPendingError(friendlyError(e));
    } finally {
      setClaiming(false);
    }
  };

  const toggleBot = async (page: PageConnection, next: boolean) => {
    setRowError(null);
    setPages((ps) => ps.map((p) => (p.id === page.id ? { ...p, bot_enabled: next } : p)));
    try {
      await api(`/api/client/pages/${page.id}`, {
        method: "PUT",
        body: JSON.stringify({ bot_enabled: next }),
      });
    } catch (e) {
      setPages((ps) => ps.map((p) => (p.id === page.id ? { ...p, bot_enabled: !next } : p)));
      setRowError(friendlyError(e));
    }
  };

  const unlink = async () => {
    if (!unlinking) return;
    setRowError(null);
    try {
      await api(`/api/client/pages/${unlinking.id}`, { method: "DELETE" });
      setUnlinking(null);
      toast.success("Page unlinked.");
      await load();
    } catch (e) {
      const msg = friendlyError(e);
      setRowError(msg);
      toast.error(msg);
      setUnlinking(null);
    }
  };

  const repairWebhook = async (page: PageConnection) => {
    setRepairing(page.id);
    setRowError(null);
    try {
      const res = await api<{ ok?: boolean; detail?: string; message?: string }>(
        `/api/client/pages/${page.id}/repair-webhook`,
        { method: "POST" }
      );
      toast.success(res.detail ?? res.message ?? "Webhook repaired — it's active now.");
      await load();
    } catch (e) {
      const msg = friendlyError(e);
      setRowError(msg);
      toast.error(msg);
    } finally {
      setRepairing(null);
    }
  };

  if (loading && !connectToken) return <LoadingPanel label="Loading your pages…" />;

  return (
    <>
      <PageHeader
        title="Globe Pages"
        description="Connect the Pages Thunder Bot should answer on Messenger."
        actions={
          <Button onClick={startConnect} loading={connecting}>
            <Globe className="h-4 w-4" aria-hidden />
            Connect Globe Page
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}
      {rowError && (
        <p className="mb-6 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {rowError}
        </p>
      )}

      {/* OAuth return: pick the page to claim */}
      {connectToken && !claimed && (
        <div className="mb-6 rounded-xl border border-brand-200 bg-brand-50/60 p-5">
          <h2 className="flex items-center gap-2 text-sm font-semibold text-brand-900">
            <PlugZap className="h-4 w-4" aria-hidden />
            Finish connecting your Page
          </h2>
          <p className="mt-1 text-sm text-brand-800">
            Globe sent you back — choose which Page Thunder Bot should manage.
          </p>
          {pendingLoading && <p className="mt-3 text-sm text-brand-800">Looking up your Pages…</p>}
          {pendingError && (
            <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
              {pendingError}
            </p>
          )}
          {pendingPages && !pendingLoading && (
            <div className="mt-4 space-y-2">
              {pendingPages.length === 0 && (
                <p className="text-sm text-brand-800">
                  No Pages were returned. Make sure you granted the app access to at least one Page, then try again.
                </p>
              )}
              {pendingPages.map((p) => (
                <label
                  key={p.page_id ?? p.id}
                  className="flex cursor-pointer items-center gap-3 rounded-lg border border-brand-200 bg-white px-4 py-3 hover:border-brand-400"
                >
                  <input
                    type="radio"
                    name="pending-page"
                    value={String(p.page_id ?? "")}
                    checked={selectedPageId === String(p.page_id ?? "")}
                    onChange={(e) => setSelectedPageId(e.target.value)}
                    className="h-4 w-4 accent-brand-700"
                  />
                  <span className="text-sm font-medium text-slate-900">{pageDisplayName(p)}</span>
                  {p.page_id && <span className="font-mono text-xs text-slate-500">{p.page_id}</span>}
                </label>
              ))}
              {pendingPages.length > 0 && (
                <div className="flex justify-end pt-1">
                  <Button size="sm" onClick={claim} loading={claiming} disabled={!selectedPageId}>
                    Connect selected Page
                  </Button>
                </div>
              )}
            </div>
          )}
        </div>
      )}

      {!loading && pages.length === 0 && !connectToken ? (
        <div className="rounded-xl border border-slate-200 bg-white">
          <EmptyState
            icon={Globe}
            title="No Globe Pages connected"
            description="Connect your business's Globe Page and Thunder Bot will reply to its Messenger chats automatically — day and night."
            action={
              <Button onClick={startConnect} loading={connecting}>
                <Globe className="h-4 w-4" aria-hidden />
                Connect Globe Page
              </Button>
            }
          />
        </div>
      ) : (
        <div className="grid gap-4 lg:grid-cols-2">
          {pages.map((p) => {
            const botOn = p.bot_enabled !== false;
            return (
              <div key={p.id} className="rounded-xl border border-slate-200 bg-white p-5">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="truncate text-base font-semibold text-slate-900">{pageDisplayName(p)}</p>
                    {p.page_id && (
                      <p className="mt-0.5 font-mono text-xs text-slate-500">{p.page_id}</p>
                    )}
                  </div>
                  <button
                    onClick={() => setUnlinking(p)}
                    aria-label={`Unlink ${pageDisplayName(p)}`}
                    className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
                  >
                    <Trash2 className="h-4 w-4" />
                  </button>
                </div>

                <div className="mt-3 flex flex-wrap items-center gap-2">
                  <Badge tone={botOn ? "success" : "neutral"} dot>
                    Bot {botOn ? "on" : "off"}
                  </Badge>
                  {p.webhook_subscribed !== undefined && (
                    <Badge tone={p.webhook_subscribed ? "info" : "warning"}>
                      {p.webhook_subscribed ? "Webhook active" : "Webhook missing"}
                    </Badge>
                  )}
                  {p.webhook_subscribed === false && (
                    <button
                      type="button"
                      onClick={() => repairWebhook(p)}
                      disabled={repairing === p.id}
                      className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-inset ring-amber-200 hover:bg-amber-100 disabled:opacity-60"
                    >
                      <Wrench className="h-3 w-3" aria-hidden />
                      {repairing === p.id ? "Repairing…" : "Repair webhook"}
                    </button>
                  )}
                  {p.connected_at && (
                    <span className="text-xs text-slate-500">
                      Connected {new Date(p.connected_at).toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" })}
                    </span>
                  )}
                </div>

                <div className="mt-4 flex items-center justify-between gap-3 border-t border-slate-100 pt-4">
                  <label className="flex items-center gap-2.5 text-sm font-medium text-slate-700">
                    <Switch
                      checked={botOn}
                      onChange={(v) => toggleBot(p, v)}
                      label={`Bot replies for ${pageDisplayName(p)}`}
                    />
                    Auto-reply
                  </label>
                  <Button variant="secondary" size="sm" onClick={() => setProfilePage(p)}>
                    <MessageSquareText className="h-4 w-4" aria-hidden />
                    Messenger profile
                  </Button>
                </div>
              </div>
            );
          })}
        </div>
      )}

      <Sheet
        open={profilePage !== null}
        onClose={() => setProfilePage(null)}
        title={profilePage ? `Messenger profile — ${pageDisplayName(profilePage)}` : "Messenger profile"}
        description="Ice breaker questions and quick links customers see in Messenger."
      >
        {profilePage && <ProfileEditor page={profilePage} onClose={() => setProfilePage(null)} />}
      </Sheet>

      <ConfirmDelete
        open={unlinking !== null}
        onClose={() => setUnlinking(null)}
        onConfirm={unlink}
        title="Unlink Page"
        description={
          unlinking
            ? `Disconnect "${pageDisplayName(unlinking)}"? Thunder Bot will stop replying to its Messenger immediately.`
            : ""
        }
      />
    </>
  );
}

export default function ClientPagesPage() {
  return (
    <Suspense fallback={<LoadingPanel label="Loading your pages…" />}>
      <PagesInner />
    </Suspense>
  );
}
