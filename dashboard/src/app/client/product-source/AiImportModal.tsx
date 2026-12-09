"use client";

import { useEffect, useRef, useState } from "react";
import { Sparkles, Upload, X } from "lucide-react";
import { API_BASE, friendlyError } from "@/lib/api";
import { useToast } from "@/components/ui/Toast";
import { Button } from "@/components/ui/Button";
import { Badge } from "@/components/ui/Badge";

interface PreviewRow {
  id?: string;
  name: string;
  price: number | string;
  original_price?: number | string;
  category?: string;
  stock?: number | string;
  description?: string;
  image_url?: string;
}

interface PreviewError {
  row: number | null;
  error: string;
}

interface ImportPreview {
  token: string;
  rows: PreviewRow[];
  errors: PreviewError[];
  warnings: string[];
  parse_mode: "direct" | "ai";
  usage: { used: number; limit: number | null };
  file_name: string;
}

interface ImportRecord {
  id: string;
  file_name: string;
  parse_mode: string;
  rows_parsed: number;
  rows_created: number;
  rows_skipped: number;
  status: string;
  created_at: string;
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

const ACCEPT = ".csv,.xlsx,.xls,.doc,.docx,.txt";

export function AiImportModal({
  open,
  onClose,
  onDone,
}: {
  open: boolean;
  onClose: () => void;
  onDone: () => void;
}) {
  const toast = useToast();
  const fileRef = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState<ImportPreview | null>(null);
  const [selected, setSelected] = useState<Set<number>>(new Set());
  const [history, setHistory] = useState<ImportRecord[]>([]);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!open) return;
    setPreview(null);
    setSelected(new Set());
    setError(null);
    void (async () => {
      try {
        const res = await fetch(`${API_BASE}/api/client/product-source/imports`, {
          headers: { ...authHeaders(), Accept: "application/json" },
        });
        const data = (await res.json().catch(() => ({}))) as { imports?: ImportRecord[] };
        if (res.ok) setHistory(data.imports ?? []);
      } catch {
        /* history is best-effort */
      }
    })();
  }, [open ]);

  if (!open) return null;

  const upload = async (file: File) => {
    setBusy(true);
    setError(null);
    setPreview(null);
    try {
      const form = new FormData();
      form.append("file", file);
      const res = await fetch(`${API_BASE}/api/client/product-source/ai-import`, {
        method: "POST",
        headers: { ...authHeaders(), Accept: "application/json" },
        body: form,
      });
      const data = (await res.json().catch(() => ({}))) as ImportPreview & { message?: string };
      if (!res.ok) throw new Error(data.message ?? `Import failed (HTTP ${res.status}).`);
      setPreview(data);
      setSelected(new Set(data.rows.map((_, i) => i)));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setBusy(false);
      if (fileRef.current) fileRef.current.value = "";
    }
  };

  const confirm = async () => {
    if (!preview || selected.size === 0) return;
    setBusy(true);
    try {
      const res = await fetch(`${API_BASE}/api/client/product-source/ai-import/confirm`, {
        method: "POST",
        headers: { ...authHeaders(), Accept: "application/json", "Content-Type": "application/json" },
        body: JSON.stringify({ token: preview.token, indexes: [...selected].sort((a, b) => a - b) }),
      });
      const data = (await res.json().catch(() => ({}))) as { created?: number; message?: string };
      if (!res.ok) throw new Error(data.message ?? `Confirm failed (HTTP ${res.status}).`);
      toast.success(`Imported ${data.created ?? 0} product${(data.created ?? 0) === 1 ? "" : "s"}.`);
      onDone();
      onClose();
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setBusy(false);
    }
  };

  const usage = preview?.usage;
  const limit = usage?.limit;
  const used = usage?.used ?? 0;
  const fits = limit == null ? null : Math.max(0, limit - used);
  const overLimit = limit != null && selected.size > (fits ?? 0);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" aria-label="AI product import">
      <div className="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-start justify-between">
          <div>
            <h2 className="flex items-center gap-2 text-lg font-semibold text-slate-900">
              <Sparkles className="h-5 w-5 text-indigo-600" aria-hidden />
              AI product import
            </h2>
            <p className="mt-1 text-sm text-slate-600">
              Upload a price list in any format — CSV, Excel, Word or plain text — and the AI will extract your products.
            </p>
          </div>
          <button onClick={onClose} className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close">
            <X className="h-5 w-5" aria-hidden />
          </button>
        </div>

        {!preview && (
          <>
            <input
              ref={fileRef}
              type="file"
              accept={ACCEPT}
              className="hidden"
              aria-label="Choose import file"
              onChange={(e) => {
                const f = e.target.files?.[0];
                if (f) void upload(f);
              }}
            />
            <button
              onClick={() => fileRef.current?.click()}
              disabled={busy}
              className="mt-4 flex w-full flex-col items-center justify-center rounded-xl border-2 border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-sm text-slate-600 hover:border-indigo-400 hover:bg-indigo-50 disabled:opacity-50"
            >
              <Upload className="mb-2 h-8 w-8 text-slate-400" aria-hidden />
              {busy ? "Reading your file…" : "Click to choose a file"}
              <span className="mt-1 text-xs text-slate-500">CSV · XLSX · XLS · DOCX · DOC · TXT — max 10 MB</span>
            </button>
            <div className="mt-4 rounded-xl bg-slate-50 p-4 text-xs text-slate-600">
              <p className="font-semibold text-slate-700">Tips for best results</p>
              <ul className="mt-1 list-disc space-y-1 pl-5">
                <li>Spreadsheets with <code>name</code> and <code>price</code> columns import instantly, no AI needed.</li>
                <li>For Word/text files, list each product with its price — e.g. “Demo Backpack — ৳1,499”.</li>
                <li>You always get a preview and pick which rows to import. Nothing is created until you confirm.</li>
              </ul>
            </div>
            {error && <p className="mt-3 text-sm text-red-600" role="alert">{error}</p>}

            {history.length > 0 && (
              <div className="mt-6">
                <h3 className="text-sm font-semibold text-slate-800">Recent imports</h3>
                <ul className="mt-2 divide-y divide-slate-100 text-sm">
                  {history.slice(0, 5).map((h) => (
                    <li key={h.id} className="flex items-center justify-between py-2">
                      <span className="truncate text-slate-700">{h.file_name}</span>
                      <span className="flex items-center gap-2 text-xs text-slate-500">
                        <Badge tone={h.status === "confirmed" ? "success" : "neutral"}>{h.status}</Badge>
                        {h.rows_created} created · {h.rows_skipped} skipped
                      </span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </>
        )}

        {preview && (
          <>
            <div className="mt-4 flex flex-wrap items-center gap-2 text-sm">
              <Badge tone={preview.parse_mode === "ai" ? "brand" : "neutral"}>
                {preview.parse_mode === "ai" ? "AI parsed" : "Direct parse"}
              </Badge>
              <span className="text-slate-600">{preview.file_name}</span>
              <span className="text-slate-500">
                {preview.rows.length} valid row{preview.rows.length === 1 ? "" : "s"}
                {preview.errors.length > 0 && ` · ${preview.errors.length} with problems`}
              </span>
            </div>

            {limit != null && (
              <div className="mt-3 rounded-xl bg-slate-50 p-3 text-sm">
                <div className="flex justify-between text-slate-700">
                  <span className="font-medium">Plan usage</span>
                  <span>
                    {used} of {limit} used{selected.size > 0 && ` — this adds ${selected.size}`}
                  </span>
                </div>
                <div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-200">
                  <div
                    className={`h-full rounded-full ${overLimit ? "bg-red-500" : "bg-indigo-600"}`}
                    style={{ width: `${Math.min(100, ((used + selected.size) / limit) * 100)}%` }}
                  />
                </div>
                {overLimit && (
                  <p className="mt-1 text-xs text-red-600" role="alert">
                    Only {fits} more product{ fits === 1 ? "" : "s"} fit your plan — uncheck some rows or upgrade.
                  </p>
                )}
              </div>
            )}

            {preview.warnings.length > 0 && (
              <ul className="mt-3 space-y-1 text-xs text-amber-700">
                {preview.warnings.map((w, i) => (
                  <li key={i}>⚠ {w}</li>
                ))}
              </ul>
            )}

            <div className="mt-3 max-h-64 overflow-y-auto rounded-xl border border-slate-200">
              <table className="w-full text-sm">
                <thead className="sticky top-0 bg-slate-50 text-left text-xs text-slate-500">
                  <tr>
                    <th className="p-2"><span className="sr-only">Select</span></th>
                    <th className="p-2">Name</th>
                    <th className="p-2">Price</th>
                    <th className="p-2">Category</th>
                  </tr>
                </thead>
                <tbody>
                  {preview.rows.map((row, i) => (
                    <tr key={i} className="border-t border-slate-100">
                      <td className="p-2">
                        <input
                          type="checkbox"
                          checked={selected.has(i)}
                          onChange={() => {
                            const next = new Set(selected);
                            if (next.has(i)) next.delete(i);
                            else next.add(i);
                            setSelected(next);
                          }}
                          aria-label={`Import ${row.name}`}
                        />
                      </td>
                      <td className="p-2 font-medium text-slate-800">{row.name}</td>
                      <td className="p-2 text-slate-600">৳{row.price}</td>
                      <td className="p-2 text-slate-500">{row.category ?? "—"}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {preview.errors.length > 0 && (
              <details className="mt-3 text-sm">
                <summary className="cursor-pointer text-slate-600">
                  {preview.errors.length} row{preview.errors.length === 1 ? "" : "s"} couldn’t be imported
                </summary>
                <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-red-600">
                  {preview.errors.slice(0, 10).map((e, i) => (
                    <li key={i}>{e.row != null ? `Row ${e.row}: ` : ""}{e.error}</li>
                  ))}
                </ul>
              </details>
            )}

            {error && <p className="mt-3 text-sm text-red-600" role="alert">{error}</p>}

            <div className="mt-4 flex justify-end gap-2">
              <Button variant="secondary" size="sm" onClick={() => { setPreview(null); setError(null); }}>
                Back
              </Button>
              <Button size="sm" onClick={confirm} disabled={busy || selected.size === 0 || overLimit}>
                {busy ? "Importing…" : `Import ${selected.size} product${selected.size === 1 ? "" : "s"}`}
              </Button>
            </div>
          </>
        )}
      </div>
    </div>
  );
}
