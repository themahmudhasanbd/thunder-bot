"use client";

import { Suspense, useCallback, useEffect, useState } from "react";
import { useSearchParams } from "next/navigation";
import { Download, Search } from "lucide-react";
import { API_BASE, api, friendlyError, displayName } from "@/lib/api";
import {
  ORDER_STATUSES,
  formatTaka,
  metaOf,
  orderItemCount,
  orderTone,
  unwrapKey,
  type Order,
  type PageMeta,
} from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { useDebouncedValue } from "@/lib/useDebounced";
import { formatDateInTz } from "@/lib/tz";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Input } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { OrderDetailModal } from "@/components/OrderDetail";

function authHeaders(): Record<string, string> {
  let token: string | null = null;
  try {
    token = window.localStorage.getItem("tb_token");
  } catch {
    /* noop */
  }
  return token ? { Authorization: `Bearer ${token}` } : {};
}

function OrdersInner() {
  const toast = useToast();
  const searchParams = useSearchParams();
  const initialSearch = searchParams.get("search") ?? "";
  const initialOrder = searchParams.get("order");

  const [rows, setRows] = useState<Order[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [status, setStatus] = useState<string>("all");
  const [search, setSearch] = useState(initialSearch);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(15);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [detailId, setDetailId] = useState<number | null>(() =>
    initialOrder && /^\d+$/.test(initialOrder) ? Number(initialOrder) : null
  );
  const [exporting, setExporting] = useState(false);
  const debouncedSearch = useDebouncedValue(search, 400);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = new URLSearchParams();
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      params.set("page", String(page));
      params.set("per_page", String(perPage));
      const res = await api<unknown>(`/api/client/orders?${params.toString()}`);
      setRows(unwrapKey<Order>(res, ["orders"]));
      setMeta(metaOf(res));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
      setMeta(null);
    } finally {
      setLoading(false);
    }
  }, [status, debouncedSearch, page, perPage]);

  useEffect(() => {
    load();
  }, [load]);

  // Reset to page 1 whenever filters change.
  useEffect(() => {
    setPage(1);
  }, [status, debouncedSearch, perPage]);

  const exportCsv = async () => {
    setExporting(true);
    try {
      const params = new URLSearchParams();
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      const res = await fetch(`${API_BASE}/api/client/orders/export?${params.toString()}`, {
        headers: { ...authHeaders(), Accept: "text/csv" },
      });
      if (!res.ok) throw new Error(`Export failed (HTTP ${res.status}).`);
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = `orders-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      toast.success("Orders exported as CSV.");
    } catch (e) {
      toast.error(friendlyError(e));
    } finally {
      setExporting(false);
    }
  };

  return (
    <>
      <PageHeader
        title="Orders"
        description="Cash-on-delivery orders the AI took for you — confirm them and keep customers updated."
        actions={
          <Button variant="secondary" size="sm" onClick={exportCsv} loading={exporting}>
            <Download className="h-4 w-4" aria-hidden />
            Export CSV
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative w-64 max-w-full">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search name, phone, order #…"
            aria-label="Search orders"
            className="pl-9"
          />
        </div>
        <Tabs
          tabs={[
            { id: "all", label: "All" },
            ...ORDER_STATUSES.map((s) => ({ id: s, label: s.charAt(0).toUpperCase() + s.slice(1) })),
          ]}
          active={status}
          onChange={setStatus}
        />
      </div>

      <DataTable<Order>
        loading={loading}
        rows={rows}
        rowKey={(r) => r.id}
        onRowClick={(r) => setDetailId(r.id)}
        meta={meta}
        onPage={setPage}
        onPerPage={setPerPage}
        emptyTitle="No orders yet"
        emptyDescription="When the AI takes a cash-on-delivery order in Messenger, it appears here with the customer's details."
        emptyAction={undefined}
        columns={[
          {
            key: "order",
            header: "Order",
            render: (r) => (
              <span className="font-mono text-xs font-medium text-slate-900">
                {displayName(r.order_number, `#${r.id}`)}
              </span>
            ),
          },
          {
            key: "customer",
            header: "Customer",
            render: (r) => (
              <div className="leading-tight">
                <p className="font-medium text-slate-900">{displayName(r.customer_name, "Unknown")}</p>
                <p className="text-xs text-slate-500">{displayName(r.customer_phone, "—")}</p>
              </div>
            ),
          },
          {
            key: "items",
            header: "Items",
            render: (r) => <span className="text-slate-600">{orderItemCount(r)}</span>,
          },
          {
            key: "total",
            header: "Total",
            render: (r) => <span className="font-semibold text-slate-900">{formatTaka(r.total)}</span>,
          },
          {
            key: "status",
            header: "Status",
            render: (r) => <Badge tone={orderTone(r.status)}>{String(r.status ?? "pending")}</Badge>,
          },
          {
            key: "date",
            header: "Placed",
            render: (r) => <span className="whitespace-nowrap text-slate-500">{formatDateInTz(r.created_at)}</span>,
          },
        ]}
      />

      <OrderDetailModal
        orderId={detailId}
        detailPath={(id) => `/api/client/orders/${id}`}
        updatePath={(id) => `/api/client/orders/${id}`}
        onClose={() => setDetailId(null)}
        onUpdated={load}
      />
    </>
  );
}

export default function ClientOrdersPage() {
  return (
    <Suspense fallback={<LoadingPanel label="Loading orders…" />}>
      <OrdersInner />
    </Suspense>
  );
}
