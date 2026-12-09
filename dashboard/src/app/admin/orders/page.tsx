"use client";

import { useCallback, useEffect, useState } from "react";
import { Download, Search } from "lucide-react";
import { API_BASE, api, friendlyError, displayName, type Workspace } from "@/lib/api";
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
import { Input, Field, Select } from "@/components/ui/Field";
import { Tabs } from "@/components/ui/Tabs";
import { ErrorBanner } from "@/components/ErrorBanner";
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

export default function AdminOrdersPage() {
  const toast = useToast();
  const [rows, setRows] = useState<Order[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [workspaces, setWorkspaces] = useState<Workspace[]>([]);
  const [workspaceId, setWorkspaceId] = useState<string>("all");
  const [status, setStatus] = useState<string>("all");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(15);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [detailId, setDetailId] = useState<number | null>(null);
  const [exporting, setExporting] = useState(false);
  const debouncedSearch = useDebouncedValue(search, 400);

  useEffect(() => {
    (async () => {
      try {
        const res = await api<unknown>("/api/admin/workspaces");
        setWorkspaces(unwrapKey<Workspace>(res, ["workspaces"]));
      } catch {
        setWorkspaces([]);
      }
    })();
  }, []);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = new URLSearchParams();
      if (workspaceId !== "all") params.set("workspace_id", workspaceId);
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      params.set("page", String(page));
      params.set("per_page", String(perPage));
      const res = await api<unknown>(`/api/admin/orders?${params.toString()}`);
      setRows(unwrapKey<Order>(res, ["orders"]));
      setMeta(metaOf(res));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
      setMeta(null);
    } finally {
      setLoading(false);
    }
  }, [workspaceId, status, debouncedSearch, page, perPage]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    setPage(1);
  }, [workspaceId, status, debouncedSearch, perPage]);

  const exportCsv = async () => {
    setExporting(true);
    try {
      const params = new URLSearchParams();
      if (workspaceId !== "all") params.set("workspace_id", workspaceId);
      if (status !== "all") params.set("status", status);
      if (debouncedSearch.trim()) params.set("search", debouncedSearch.trim());
      const res = await fetch(`${API_BASE}/api/admin/orders/export?${params.toString()}`, {
        headers: { ...authHeaders(), Accept: "text/csv" },
      });
      if (!res.ok) throw new Error(`Export failed (HTTP ${res.status}).`);
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = `orders-all-${new Date().toISOString().slice(0, 10)}.csv`;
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
        description="Every COD order across all workspaces — step in when a store needs help."
        actions={
          <Button variant="secondary" size="sm" onClick={exportCsv} loading={exporting}>
            <Download className="h-4 w-4" aria-hidden />
            Export CSV
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <div className="mb-4 flex flex-wrap items-end gap-4">
        <div className="w-56 max-w-full">
          <Field label="Workspace">
            <Select value={workspaceId} onChange={(e) => setWorkspaceId(e.target.value)}>
              <option value="all">All workspaces</option>
              {workspaces.map((w) => (
                <option key={w.id} value={String(w.id)}>
                  {displayName(w.name)}
                </option>
              ))}
            </Select>
          </Field>
        </div>
        <div className="relative w-56 max-w-full">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search name, phone, order #…"
            aria-label="Search orders"
            className="pl-9"
          />
        </div>
        <div className="flex-1" />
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
        emptyTitle="No orders"
        emptyDescription="Orders taken by the AI across all client stores will appear here."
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
            key: "workspace",
            header: "Store",
            render: (r) => displayName(r.workspace_name, "—"),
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
        detailPath={(id) => `/api/admin/orders/${id}`}
        updatePath={(id) => `/api/admin/orders/${id}`}
        onClose={() => setDetailId(null)}
        onUpdated={load}
      />
    </>
  );
}
