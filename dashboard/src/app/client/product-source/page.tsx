"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { Database, Download, Sparkles, Upload } from "lucide-react";
import { API_BASE, ApiError, api, friendlyError, displayName, type ProductSource } from "@/lib/api";
import { normalizeCatalog, type CatalogProduct } from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { Field, Input, Textarea, Select } from "@/components/ui/Field";
import { Badge } from "@/components/ui/Badge";
import { FaqEditor, normalizeFaqs, type FaqItem } from "@/components/ui/FaqEditor";
import { CatalogManager } from "@/components/CatalogManager";
import { AiImportModal } from "./AiImportModal";
import { ErrorBanner } from "@/components/ErrorBanner";
import { EmptyState } from "@/components/ui/EmptyState";
import { LoadingPanel } from "@/components/ui/Spinner";

interface ImportSummary {
  created?: number;
  updated?: number;
  skipped?: number;
  errors?: string[];
}

function authHeaders(): Record<string, string> {
  let token: string | null = null;
  try {
    token = window.localStorage.getItem("tb_token");
  } catch {
    /* noop */
  }
  return token ? { Authorization: `Bearer ${token}` } : {};
}

function downloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

export default function ClientProductSourcePage() {
  const toast = useToast();
  const fileRef = useRef<HTMLInputElement>(null);
  const [source, setSource] = useState<ProductSource | null>(null);
  const [name, setName] = useState("");
  const [persona, setPersona] = useState("");
  const [faqs, setFaqs] = useState<FaqItem[]>([]);
  const [catalog, setCatalog] = useState<CatalogProduct[]>([]);
  const [otherConfig, setOtherConfig] = useState<Record<string, unknown>>({});
  const [configText, setConfigText] = useState("{}");
  const [error, setError] = useState<string | null>(null);
  const [fieldError, setFieldError] = useState<string | null>(null);
  const [noSource, setNoSource] = useState(false);
  const [saving, setSaving] = useState(false);
  const [loading, setLoading] = useState(true);
  const [importing, setImporting] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [importSummary, setImportSummary] = useState<ImportSummary | null>(null);
  const [aiImportOpen, setAiImportOpen] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    setNoSource(false);
    try {
      const res = await api<ProductSource | { product_source: ProductSource }>("/api/client/product-source");
      const s = (res as { product_source?: ProductSource }).product_source ?? (res as ProductSource);
      setSource(s);
      setName(String(s.name ?? ""));
      setPersona(String(s.bot_persona ?? ""));
      setFaqs(normalizeFaqs(s.knowledge_base));
      const cfg = (s.config ?? {}) as Record<string, unknown>;
      const { catalog: rawCatalog, ...rest } = cfg;
      setCatalog(normalizeCatalog(rawCatalog));
      setOtherConfig(rest);
      setConfigText(s.config ? JSON.stringify(s.config, null, 2) : "{}");
    } catch (e) {
      if (e instanceof ApiError && e.status === 404) {
        // The API contract returns 404 when the workspace has no product source yet.
        setNoSource(true);
        setSource(null);
      } else {
        setError(friendlyError(e));
      }
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const manual = (source?.type ?? "manual") === "manual";

  const ORDER_FIELD_DEFS = [
    { key: "name", label: "Customer name" },
    { key: "phone", label: "Phone number" },
    { key: "address", label: "Delivery address" },
  ];
  const orderFieldValue = (key: string): string => {
    const of = (otherConfig.order_fields ?? {}) as Record<string, unknown>;
    const v = of[key];
    return v === "optional" ? "optional" : "required";
  };
  const setOrderField = (key: string, value: string) => {
    const of = (otherConfig.order_fields ?? {}) as Record<string, unknown>;
    setOtherConfig({ ...otherConfig, order_fields: { name: "required", phone: "required", address: "required", ...of, [key]: value } });
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setFieldError(null);
    let config: Record<string, unknown>;
    if (manual) {
      config = { ...otherConfig, catalog };
    } else {
      try {
        config = configText.trim() ? (JSON.parse(configText) as Record<string, unknown>) : {};
      } catch {
        setFieldError("Config is not valid JSON. Fix the syntax and try again.");
        return;
      }
    }
    setSaving(true);
    try {
      await api("/api/client/product-source", {
        method: "PUT",
        body: JSON.stringify({
          name: name.trim(),
          bot_persona: persona.trim(),
          knowledge_base: faqs,
          config,
        }),
      });
      toast.success("Saved. Thunder Bot will use the updated details from now on.");
    } catch (err) {
      const msg = friendlyError(err);
      setFieldError(msg);
      toast.error(msg);
    } finally {
      setSaving(false);
    }
  };

  const exportCsv = async () => {
    setExporting(true);
    try {
      const res = await fetch(`${API_BASE}/api/client/product-source/export`, {
        headers: { ...authHeaders(), Accept: "text/csv" },
      });
      if (!res.ok) throw new Error(`Export failed (HTTP ${res.status}).`);
      downloadBlob(await res.blob(), `catalog-${new Date().toISOString().slice(0, 10)}.csv`);
      toast.success("Catalog exported as CSV.");
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setExporting(false);
    }
  };

  const importCsv = async (file: File) => {
    setImporting(true);
    setImportSummary(null);
    try {
      const form = new FormData();
      form.append("file", file);
      const res = await fetch(`${API_BASE}/api/client/product-source/import`, {
        method: "POST",
        headers: { ...authHeaders(), Accept: "application/json" },
        body: form,
      });
      const data = (await res.json().catch(() => ({}))) as ImportSummary & { message?: string };
      if (!res.ok) throw new Error(data.message ?? `Import failed (HTTP ${res.status}).`);
      setImportSummary(data);
      const created = data.created ?? 0;
      const updated = data.updated ?? 0;
      toast.success(`Import done: ${created} created, ${updated} updated, ${data.skipped ?? 0} skipped.`);
      await load();
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setImporting(false);
      if (fileRef.current) fileRef.current.value = "";
    }
  };

  const bulkDeleteProducts = async (ids: string[]) => {
    try {
      const res = await api<{ deleted?: number }>("/api/client/product-source/products/bulk-delete", {
        method: "POST",
        body: JSON.stringify({ ids }),
      });
      toast.success(`${res.deleted ?? ids.length} product${ids.length === 1 ? "" : "s"} deleted.`);
      await load();
    } catch (e) {
      toast.error(friendlyError(e));
      throw e;
    }
  };

  if (loading) return <LoadingPanel label="Loading your catalog…" />;

  return (
    <>
      <PageHeader
        title="Product source"
        description="Teach Thunder Bot about your products and how it should talk to customers."
        actions={
          <div className="flex items-center gap-2">
            {source?.type ? <Badge tone="brand">{displayName(source.type)}</Badge> : null}
            <input
              ref={fileRef}
              type="file"
              accept=".csv,text/csv"
              className="hidden"
              aria-label="Import products CSV"
              onChange={(e) => {
                const f = e.target.files?.[0];
                if (f) void importCsv(f);
              }}
            />
            <Button variant="secondary" size="sm" onClick={() => fileRef.current?.click()} loading={importing}>
              <Upload className="h-4 w-4" aria-hidden />
              Import CSV
            </Button>
            <Button variant="secondary" size="sm" onClick={() => setAiImportOpen(true)}>
              <Sparkles className="h-4 w-4" aria-hidden />
              AI Import
            </Button>
            <Button variant="secondary" size="sm" onClick={exportCsv} loading={exporting}>
              <Download className="h-4 w-4" aria-hidden />
              Export CSV
            </Button>
          </div>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {noSource && !error && (
        <EmptyState
          icon={Database}
          title="No product source yet"
          description="Your workspace does not have a product source. Ask an admin to create one, then come back to manage the catalog."
        />
      )}

      {importSummary && (
        <div className="mb-6 rounded-xl border border-slate-200 bg-white p-4 text-sm" role="status">
          <p className="font-semibold text-slate-900">Import summary</p>
          <p className="mt-1 text-slate-600">
            {importSummary.created ?? 0} created · {importSummary.updated ?? 0} updated ·{" "}
            {importSummary.skipped ?? 0} skipped
          </p>
          {(importSummary.errors ?? []).length > 0 && (
            <ul className="mt-2 list-disc space-y-1 pl-5 text-red-600">
              {importSummary.errors!.slice(0, 10).map((err, i) => (
                <li key={i}>{err}</li>
              ))}
              {importSummary.errors!.length > 10 && (
                <li>…and {importSummary.errors!.length - 10} more</li>
              )}
            </ul>
          )}
          <button
            onClick={() => setImportSummary(null)}
            className="mt-2 text-xs font-medium text-slate-500 hover:text-slate-700"
          >
            Dismiss
          </button>
        </div>
      )}

      {!error && !noSource && (
        <form onSubmit={save} className="max-w-3xl space-y-6">

          <div className="rounded-xl border border-slate-200 bg-white p-6">
            <h2 className="text-sm font-semibold text-slate-900">Catalog</h2>
            <p className="mt-0.5 text-sm text-slate-500">The name your team sees for this product feed.</p>
            <div className="mt-4">
              <Field label="Source name">
                <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Main catalog" />
              </Field>
            </div>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-6">
            <h2 className="text-sm font-semibold text-slate-900">Bot persona</h2>
            <p className="mt-0.5 text-sm text-slate-500">
              Who the AI is when it chats: tone, language, and how it sells.
            </p>
            <div className="mt-4">
              <Field label="Persona instructions">
                <Textarea
                  value={persona}
                  onChange={(e) => setPersona(e.target.value)}
                  className="min-h-[140px]"
                  placeholder="You are a friendly sales assistant for a Dhaka fashion store. Match the customer's language — Bengali or English. Keep replies short and warm…"
                />
              </Field>
            </div>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-6">
            <h2 className="text-sm font-semibold text-slate-900">Knowledge base</h2>
            <p className="mt-0.5 text-sm text-slate-500">
              Frequently asked questions and the answers the AI should give.
            </p>
            <div className="mt-4">
              <FaqEditor value={source?.knowledge_base} onChange={setFaqs} />
            </div>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-6">
            <h2 className="text-sm font-semibold text-slate-900">Products</h2>
            <p className="mt-0.5 text-sm text-slate-500">
              What the AI recommends in chat and takes orders for. Changes save with the button below.
            </p>
            <div className="mt-4">
              {manual ? (
                <CatalogManager catalog={catalog} onChange={setCatalog} onBulkDelete={bulkDeleteProducts} />
              ) : (
                <Field
                  label="Adapter config (JSON)"
                  hint="This adapter doesn't use the product manager — edit its config as JSON."
                  error={fieldError}
                >
                  <Textarea
                    value={configText}
                    onChange={(e) => setConfigText(e.target.value)}
                    className="min-h-[120px] font-mono text-xs"
                    spellCheck={false}
                  />
                </Field>
              )}
            </div>
          </div>

          {manual && fieldError && (
            <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
              {fieldError}
            </p>
          )}

          <div className="rounded-xl border border-slate-200 bg-white p-6">
            <h2 className="text-sm font-semibold text-slate-900">Order fields</h2>
            <p className="mt-0.5 text-sm text-slate-500">
              What the AI must collect from the customer before placing a cash-on-delivery order.
            </p>
            <div className="mt-4 grid gap-3 sm:grid-cols-3">
              {ORDER_FIELD_DEFS.map((f) => (
                <Field key={f.key} label={f.label}>
                  <Select value={orderFieldValue(f.key)} onChange={(e) => setOrderField(f.key, e.target.value)}>
                    <option value="required">Required</option>
                    <option value="optional">Optional</option>
                  </Select>
                </Field>
              ))}
            </div>
          </div>

          <div className="flex justify-end">
            <Button type="submit" loading={saving}>
              Save changes
            </Button>
          </div>
        </form>
      )}
      <AiImportModal open={aiImportOpen} onClose={() => setAiImportOpen(false)} onDone={load} />
    </>
  );
}
