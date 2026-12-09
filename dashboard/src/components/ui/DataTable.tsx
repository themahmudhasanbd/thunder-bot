import type { ReactNode } from "react";
import { cn } from "@/lib/cn";
import { EmptyState } from "./EmptyState";
import { Button } from "./Button";
import { Select } from "./Field";

export interface Column<T> {
  key: string;
  header: string;
  render?: (row: T) => ReactNode;
  className?: string;
  headerClassName?: string;
}

/** Laravel-style paginator meta. All fields optional — the footer degrades gracefully. */
export interface TableMeta {
  current_page?: number;
  last_page?: number;
  per_page?: number;
  total?: number;
}

interface DataTableProps<T> {
  columns: Column<T>[];
  rows: T[];
  rowKey: (row: T, index: number) => string | number;
  onRowClick?: (row: T) => void;
  loading?: boolean;
  emptyTitle?: string;
  emptyDescription?: string;
  emptyAction?: ReactNode;
  /** When provided, a pagination footer renders under the table. */
  meta?: TableMeta | null;
  onPage?: (page: number) => void;
  onPerPage?: (perPage: number) => void;
}

const PER_PAGE_OPTIONS = [10, 15, 25, 50, 100];

function PaginationFooter({
  meta,
  onPage,
  onPerPage,
}: {
  meta: TableMeta;
  onPage?: (page: number) => void;
  onPerPage?: (perPage: number) => void;
}) {
  const cur = meta.current_page ?? 1;
  const last = meta.last_page ?? 1;
  const perPage = meta.per_page ?? 15;
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-4 py-3">
      <span className="text-xs text-slate-500">
        {meta.total !== undefined ? (
          <>
            <span className="font-semibold text-slate-700">{meta.total.toLocaleString()}</span> total
          </>
        ) : (
          `Page ${cur} of ${last}`
        )}
      </span>
      <div className="flex items-center gap-2">
        {onPerPage && (
          <label className="flex items-center gap-1.5 text-xs text-slate-500">
            Per page
            <Select
              value={String(perPage)}
              onChange={(e) => onPerPage(Number(e.target.value))}
              aria-label="Rows per page"
              className="h-8 w-auto px-2 py-1 text-xs"
            >
              {PER_PAGE_OPTIONS.map((n) => (
                <option key={n} value={n}>
                  {n}
                </option>
              ))}
            </Select>
          </label>
        )}
        {onPage && last > 1 && (
          <>
            <Button variant="secondary" size="sm" disabled={cur <= 1} onClick={() => onPage(cur - 1)}>
              Previous
            </Button>
            <span className="text-xs text-slate-500">
              Page {cur} of {last}
            </span>
            <Button
              variant="secondary"
              size="sm"
              disabled={cur >= last}
              onClick={() => onPage(cur + 1)}
            >
              Next
            </Button>
          </>
        )}
      </div>
    </div>
  );
}

export function DataTable<T>({
  columns,
  rows,
  rowKey,
  onRowClick,
  loading = false,
  emptyTitle = "Nothing here yet",
  emptyDescription,
  emptyAction,
  meta,
  onPage,
  onPerPage,
}: DataTableProps<T>) {
  if (loading) {
    return (
      <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div className="space-y-3 p-5">
          {[0, 1, 2, 3].map((i) => (
            <div key={i} className="h-10 animate-pulse rounded-lg bg-slate-100" />
          ))}
        </div>
      </div>
    );
  }

  if (rows.length === 0) {
    return (
      <div className="rounded-xl border border-slate-200 bg-white">
        <EmptyState title={emptyTitle} description={emptyDescription} action={emptyAction} />
      </div>
    );
  }

  return (
    <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <div className="overflow-x-auto">
      <table className="w-full min-w-[640px] border-collapse text-sm">
        <thead>
          <tr className="border-b border-slate-200 bg-slate-50/60">
            {columns.map((c) => (
              <th
                key={c.key}
                className={cn(
                  "px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500",
                  c.headerClassName
                )}
              >
                {c.header}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, i) => (
            <tr
              key={rowKey(row, i)}
              onClick={onRowClick ? () => onRowClick(row) : undefined}
              className={cn(
                "border-b border-slate-100 last:border-0 transition-colors",
                onRowClick ? "cursor-pointer hover:bg-brand-50/50" : "hover:bg-slate-50/70"
              )}
            >
              {columns.map((c) => (
                <td key={c.key} className={cn("px-4 py-3.5 align-middle text-slate-700", c.className)}>
                  {c.render ? c.render(row) : String((row as Record<string, unknown>)[c.key] ?? "—")}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
      </div>
      {meta && (onPage || onPerPage) && (
        <PaginationFooter meta={meta} onPage={onPage} onPerPage={onPerPage} />
      )}
    </div>
  );
}
