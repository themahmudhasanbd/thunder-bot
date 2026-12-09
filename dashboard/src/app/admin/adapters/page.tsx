"use client";

import { useCallback, useEffect, useState } from "react";
import { Plug2 } from "lucide-react";
import { api, unwrap, friendlyError, type Adapter } from "@/lib/api";
import { PageHeader } from "@/components/ui/PageHeader";
import { Badge } from "@/components/ui/Badge";
import { ErrorBanner } from "@/components/ErrorBanner";
import { EmptyState } from "@/components/ui/EmptyState";
import { LoadingPanel } from "@/components/ui/Spinner";

export default function AdaptersPage() {
  const [adapters, setAdapters] = useState<Adapter[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/admin/adapters");
      setAdapters(unwrap<Adapter>(res));
    } catch (e) {
      setError(friendlyError(e));
      setAdapters([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <>
      <PageHeader
        title="Adapters"
        description="Product catalog integrations Thunder Bot can read. Pick one when adding a product source."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading adapters…" />
      ) : adapters.length === 0 ? (
        <div className="rounded-xl border border-slate-200 bg-white">
          <EmptyState
            icon={Plug2}
            title="No adapters registered"
            description="The backend reports no catalog adapters yet. They appear here once the API exposes them."
          />
        </div>
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {adapters.map((a) => (
            <div key={a.type} className="rounded-xl border border-slate-200 bg-white p-5 transition-shadow hover:shadow-md">
              <div className="flex items-start justify-between gap-3">
                <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-100">
                  <Plug2 className="h-5 w-5" aria-hidden />
                </span>
                <Badge tone="neutral" className="font-mono">{a.type}</Badge>
              </div>
              <h2 className="mt-4 text-base font-semibold text-slate-900">{a.label}</h2>
              {a.description && <p className="mt-1 text-sm text-slate-500">{a.description}</p>}
            </div>
          ))}
        </div>
      )}
    </>
  );
}
