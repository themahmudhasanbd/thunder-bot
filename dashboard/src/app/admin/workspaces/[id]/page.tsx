"use client";

import { useCallback, useEffect, useState } from "react";
import { useParams } from "next/navigation";
import Link from "next/link";
import { ArrowLeft, Pencil, Plus, Trash2 } from "lucide-react";
import {api, unwrap, friendlyError, displayName, type Adapter, type FbPage, type ProductSource, type Workspace, type WorkspaceDetail} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { Tabs } from "@/components/ui/Tabs";
import { DataTable } from "@/components/ui/DataTable";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select, Textarea } from "@/components/ui/Field";
import { Sheet } from "@/components/ui/Sheet";
import { ConfirmDelete } from "@/components/ui/Modal";
import { Switch } from "@/components/ui/Switch";
import { Badge, statusTone } from "@/components/ui/Badge";
import { FaqEditor, normalizeFaqs, type FaqItem } from "@/components/ui/FaqEditor";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";

/* ------------------------------------------------------------------ */
/* Page (Facebook page) forms                                          */
/* ------------------------------------------------------------------ */

function PageForm({
  initial,
  workspaceId,
  onDone,
}: {
  initial?: FbPage | null;
  workspaceId: number;
  onDone: () => void;
}) {
  const [name, setName] = useState(String(initial?.name ?? initial?.page_name ?? ""));
  const [pageId, setPageId] = useState(String(initial?.page_id ?? ""));
  const [pageToken, setPageToken] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setSaving(true);
    try {
      // page_token is required by the API on create; on edit a supplied token rotates it.
      const body = JSON.stringify({
        name: name.trim(),
        page_id: pageId.trim(),
        ...(pageToken.trim() ? { page_token: pageToken.trim() } : {}),
      });
      if (initial) {
        await api(`/api/admin/workspaces/${workspaceId}/pages/${initial.id}`, { method: "PUT", body });
      } else {
        await api(`/api/admin/workspaces/${workspaceId}/pages`, { method: "POST", body });
      }
      onDone();
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <form onSubmit={submit} className="space-y-4">
      <Field label="Page name" error={error}>
        <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Dhaka Fashion House" required autoFocus />
      </Field>
      <Field label="Facebook Page ID" hint="The numeric Page ID from the Page's About section.">
        <Input value={pageId} onChange={(e) => setPageId(e.target.value)} placeholder="e.g. 104293847561203" required />
      </Field>
      <Field
        label={initial ? "New page token (optional)" : "Page access token"}
        hint={initial ? "Leave blank to keep the current token." : "A Page access token from Meta Business settings."}
      >
        <Input
          type="password"
          value={pageToken}
          onChange={(e) => setPageToken(e.target.value)}
          placeholder="EAAG..."
          required={!initial}
          autoComplete="off"
        />
      </Field>
      <div className="flex justify-end gap-2 pt-2">
        <Button
          type="submit"
          loading={saving}
          disabled={!name.trim() || !pageId.trim() || (!initial && !pageToken.trim())}
        >
          {initial ? "Save changes" : "Connect page"}
        </Button>
      </div>
    </form>
  );
}

/* ------------------------------------------------------------------ */
/* Product source forms                                                */
/* ------------------------------------------------------------------ */

function SourceForm({
  initial,
  workspaceId,
  adapters,
  onDone,
}: {
  initial?: ProductSource | null;
  workspaceId: number;
  adapters: Adapter[];
  onDone: () => void;
}) {
  const [type, setType] = useState(String(initial?.type ?? adapters[0]?.type ?? ""));
  const [name, setName] = useState(String(initial?.name ?? ""));
  const [persona, setPersona] = useState(String(initial?.bot_persona ?? ""));
  const [faqs, setFaqs] = useState<FaqItem[]>(() => normalizeFaqs(initial?.knowledge_base));
  const [configText, setConfigText] = useState(() =>
    initial?.config ? JSON.stringify(initial.config, null, 2) : "{\n  \n}"
  );
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    let config: Record<string, unknown> = {};
    try {
      config = configText.trim() ? (JSON.parse(configText) as Record<string, unknown>) : {};
    } catch {
      setError("Config is not valid JSON. Fix the syntax and try again.");
      return;
    }
    setSaving(true);
    try {
      const body = JSON.stringify({
        workspace_id: workspaceId,
        type,
        name: name.trim(),
        config,
        bot_persona: persona.trim(),
        knowledge_base: faqs,
      });
      if (initial) {
        await api(`/api/admin/workspaces/${workspaceId}/product-sources/${initial.id}`, { method: "PUT", body });
      } else {
        await api(`/api/admin/workspaces/${workspaceId}/product-sources`, { method: "POST", body });
      }
      onDone();
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <form onSubmit={submit} className="space-y-5">
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Source name">
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Main catalog" required autoFocus />
        </Field>
        <Field label="Adapter type" hint="How Thunder Bot reads this catalog.">
          <Select value={type} onChange={(e) => setType(e.target.value)} disabled={!!initial}>
            {adapters.map((a) => (
              <option key={a.type} value={a.type}>
                {a.label} ({a.type})
              </option>
            ))}
          </Select>
        </Field>
      </div>

      <Field label="Bot persona" hint="Who the AI is: tone, language, sales style.">
        <Textarea
          value={persona}
          onChange={(e) => setPersona(e.target.value)}
          placeholder="You are a friendly sales assistant for a Dhaka fashion store. Reply in Bengali or English, matching the customer…"
          className="min-h-[120px]"
        />
      </Field>

      <div>
        <span className="mb-1.5 block text-sm font-medium text-slate-700">Knowledge base (FAQ)</span>
        <p className="mb-3 text-xs text-slate-500">
          Questions customers ask often, with the answers the AI should give.
        </p>
        <FaqEditor value={initial?.knowledge_base} onChange={setFaqs} />
      </div>

      <Field label="Adapter config (JSON)" hint="Adapter-specific settings, e.g. API base URL or credentials reference.">
        <Textarea
          value={configText}
          onChange={(e) => setConfigText(e.target.value)}
          className="min-h-[120px] font-mono text-xs"
          spellCheck={false}
        />
      </Field>

      {error && (
        <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {error}
        </p>
      )}

      <div className="flex justify-end gap-2">
        <Button type="submit" loading={saving} disabled={!name.trim() || !type}>
          {initial ? "Save changes" : "Add product source"}
        </Button>
      </div>
    </form>
  );
}

/* ------------------------------------------------------------------ */
/* Detail page                                                         */
/* ------------------------------------------------------------------ */

export default function WorkspaceDetailPage() {
  const params = useParams();
  const id = String(params.id);

  const [workspace, setWorkspace] = useState<Workspace | null>(null);
  const [pages, setPages] = useState<FbPage[]>([]);
  const [sources, setSources] = useState<ProductSource[]>([]);
  const [adapters, setAdapters] = useState<Adapter[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [tab, setTab] = useState("pages");

  const [pageSheet, setPageSheet] = useState<{ open: boolean; initial: FbPage | null }>({ open: false, initial: null });
  const [sourceSheet, setSourceSheet] = useState<{ open: boolean; initial: ProductSource | null }>({ open: false, initial: null });
  const [confirm, setConfirm] = useState<{ kind: "page" | "source"; row: FbPage | ProductSource } | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [detail, adapterList] = await Promise.all([
        api<unknown>(`/api/admin/workspaces/${id}`),
        api<unknown>("/api/admin/adapters").catch(() => []),
      ]);
      const d = detail as Partial<WorkspaceDetail>;
      setWorkspace((d.workspace as Workspace) ?? null);
      setPages(Array.isArray(d.pages) ? d.pages : unwrap<FbPage>(d.pages));
      setSources(Array.isArray(d.product_sources) ? d.product_sources : unwrap<ProductSource>(d.product_sources));
      setAdapters(unwrap<Adapter>(adapterList));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => {
    load();
  }, [load]);

  const doDelete = async () => {
    if (!confirm) return;
    setBusy(true);
    try {
      const path =
        confirm.kind === "page"
          ? `/api/admin/workspaces/${id}/pages/${confirm.row.id}`
          : `/api/admin/workspaces/${id}/product-sources/${confirm.row.id}`;
      await api(path, { method: "DELETE" });
      setConfirm(null);
      await load();
    } catch (e) {
      setError(friendlyError(e));
      setConfirm(null);
    } finally {
      setBusy(false);
    }
  };

  const toggleBot = async (page: FbPage, next: boolean) => {
    setPages((ps) => ps.map((p) => (p.id === page.id ? { ...p, bot_enabled: next } : p)));
    try {
      await api(`/api/admin/workspaces/${id}/pages/${page.id}`, {
        method: "PUT",
        body: JSON.stringify({ bot_enabled: next }),
      });
    } catch (e) {
      setPages((ps) => ps.map((p) => (p.id === page.id ? { ...p, bot_enabled: !next } : p)));
      setError(friendlyError(e));
    }
  };

  if (loading) {
    return <LoadingPanel label="Loading workspace…" />;
  }

  return (
    <>
      <div className="mb-6">
        <Link
          href="/admin/workspaces"
          className="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
        >
          <ArrowLeft className="h-4 w-4" aria-hidden />
          Workspaces
        </Link>
        <PageHeader
          title={workspace ? displayName(workspace.name) : "Workspace"}
          description={workspace?.created_at ? `Created ${formatDateInTz(workspace.created_at)}` : undefined}
        />
      </div>

      {error && <ErrorBanner message={error} onRetry={load} />}

      <Tabs
        tabs={[
          { id: "pages", label: "Pages", badge: pages.length ? <Badge tone="neutral">{pages.length}</Badge> : undefined },
          { id: "sources", label: "Product Sources", badge: sources.length ? <Badge tone="neutral">{sources.length}</Badge> : undefined },
        ]}
        active={tab}
        onChange={setTab}
      />

      {tab === "pages" && (
        <div className="pt-6">
          <div className="mb-4 flex justify-end">
            <Button size="sm" onClick={() => setPageSheet({ open: true, initial: null })}>
              <Plus className="h-4 w-4" aria-hidden />
              Connect page
            </Button>
          </div>
          <DataTable<FbPage>
            rows={pages}
            rowKey={(r) => r.id}
            emptyTitle="No pages connected"
            emptyDescription="Connect this workspace's Facebook Page so Thunder Bot can start answering its Messenger."
            columns={[
              {
                key: "name",
                header: "Page",
                render: (r) => <span className="font-medium text-slate-900">{displayName(r.name ?? r.page_name)}</span>,
              },
              { key: "page_id", header: "Page ID", render: (r) => <span className="font-mono text-xs">{displayName(r.page_id)}</span> },
              {
                key: "status",
                header: "Connection",
                render: (r) => (
                  <span className="flex flex-wrap items-center gap-1.5">
                    <Badge tone={statusTone(String(r.status ?? "connected"))}>{String(r.status ?? "connected")}</Badge>
                    {r.webhook_subscribed !== undefined && (
                      <Badge tone={r.webhook_subscribed ? "info" : "warning"}>
                        {r.webhook_subscribed ? "Webhook" : "No webhook"}
                      </Badge>
                    )}
                  </span>
                ),
              },
              {
                key: "bot",
                header: "Bot replies",
                render: (r) => (
                  <Switch
                    checked={r.bot_enabled !== false}
                    onChange={(v) => toggleBot(r, v)}
                    label={`Bot replies for ${displayName(r.name ?? r.page_name)}`}
                  />
                ),
              },
              {
                key: "actions",
                header: "",
                headerClassName: "w-24",
                render: (r) => (
                  <div className="flex justify-end gap-1">
                    <button
                      onClick={() => setPageSheet({ open: true, initial: r })}
                      aria-label={`Edit ${r.name}`}
                      className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                    >
                      <Pencil className="h-4 w-4" />
                    </button>
                    <button
                      onClick={() => setConfirm({ kind: "page", row: r })}
                      aria-label={`Unlink ${r.name}`}
                      title="Unlink page"
                      className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                ),
              },
            ]}
          />
        </div>
      )}

      {tab === "sources" && (
        <div className="pt-6">
          <div className="mb-4 flex justify-end">
            <Button size="sm" onClick={() => setSourceSheet({ open: true, initial: null })}>
              <Plus className="h-4 w-4" aria-hidden />
              Add product source
            </Button>
          </div>
          <DataTable<ProductSource>
            rows={sources}
            rowKey={(r) => r.id}
            emptyTitle="No product sources"
            emptyDescription="Add a catalog so the AI can recommend real products and take COD orders."
            columns={[
              {
                key: "name",
                header: "Source",
                render: (r) => <span className="font-medium text-slate-900">{displayName(r.name)}</span>,
              },
              {
                key: "type",
                header: "Adapter",
                render: (r) => {
                  const label = adapters.find((a) => a.type === r.type)?.label;
                  return <Badge tone="brand">{label ?? r.type}</Badge>;
                },
              },
              {
                key: "persona",
                header: "Persona",
                render: (r) => (
                  <span className="block max-w-xs truncate text-slate-500">{displayName(r.bot_persona, "—")}</span>
                ),
              },
              {
                key: "actions",
                header: "",
                headerClassName: "w-24",
                render: (r) => (
                  <div className="flex justify-end gap-1">
                    <button
                      onClick={() => setSourceSheet({ open: true, initial: r })}
                      aria-label={`Edit ${r.name}`}
                      className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                    >
                      <Pencil className="h-4 w-4" />
                    </button>
                    <button
                      onClick={() => setConfirm({ kind: "source", row: r })}
                      aria-label={`Delete ${r.name}`}
                      className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                ),
              },
            ]}
          />
        </div>
      )}

      <Sheet
        open={pageSheet.open}
        onClose={() => setPageSheet({ open: false, initial: null })}
        title={pageSheet.initial ? "Edit page" : "Connect Facebook Page"}
        description="Thunder Bot will reply to Messenger chats on this page."
      >
        {workspace && (
          <PageForm
            initial={pageSheet.initial}
            workspaceId={workspace.id}
            onDone={() => { setPageSheet({ open: false, initial: null }); load(); }}
          />
        )}
      </Sheet>

      <Sheet
        open={sourceSheet.open}
        onClose={() => setSourceSheet({ open: false, initial: null })}
        title={sourceSheet.initial ? "Edit product source" : "Add product source"}
        description="Where the AI finds products, and how it should talk about them."
      >
        {workspace && (
          <SourceForm
            initial={sourceSheet.initial}
            workspaceId={workspace.id}
            adapters={adapters.length ? adapters : [{ type: "manual", label: "Manual catalog" }]}
            onDone={() => { setSourceSheet({ open: false, initial: null }); load(); }}
          />
        )}
      </Sheet>

      <ConfirmDelete
        open={confirm !== null}
        onClose={() => setConfirm(null)}
        onConfirm={doDelete}
        deleting={busy}
        title={confirm?.kind === "page" ? "Disconnect this page?" : "Delete this product source?"}
        description={
          confirm?.kind === "page"
            ? "Thunder Bot will stop replying to this page's Messenger. Conversation history is kept."
            : "The AI will no longer use this catalog when replying to customers."
        }
      />
    </>
  );
}
