"use client";

import { useMemo, useState } from "react";
import { ImageIcon, Pencil, Plus, Trash2 } from "lucide-react";
import { Badge } from "./ui/Badge";
import { Button } from "./ui/Button";
import { Field, Input, Textarea } from "./ui/Field";
import { Modal, ConfirmDelete, ConfirmDialog } from "./ui/Modal";
import { DataTable } from "./ui/DataTable";
import { formatTaka, normalizeCatalog, type CatalogProduct } from "@/lib/domain";

interface CatalogManagerProps {
  catalog: unknown;
  onChange: (products: CatalogProduct[]) => void;
  /** When provided, bulk deletion calls this (server-side) instead of local removal. */
  onBulkDelete?: (ids: string[]) => Promise<void>;
}

const EMPTY: CatalogProduct = {
  id: "",
  name: "",
  price: 0,
  original_price: undefined,
  currency: "BDT",
  description: "",
  category: "",
  brand: "",
  image_url: "",
  stock: undefined,
};

function stockTone(stock?: number): "danger" | "warning" | "neutral" {
  if (stock === undefined) return "neutral";
  if (stock <= 0) return "danger";
  if (stock < 5) return "warning";
  return "neutral";
}

function stockLabel(stock?: number): string {
  if (stock === undefined) return "—";
  if (stock <= 0) return "Out of stock";
  return String(stock);
}

function ProductModal({
  initial,
  onClose,
  onSave,
}: {
  initial: CatalogProduct | null;
  onClose: () => void;
  onSave: (product: CatalogProduct) => void;
}) {
  const [draft, setDraft] = useState<CatalogProduct>(() =>
    initial ? { ...initial } : { ...EMPTY, id: `p-${Date.now()}` }
  );
  const [errors, setErrors] = useState<Record<string, string>>({});
  const set = <K extends keyof CatalogProduct>(key: K, value: CatalogProduct[K]) =>
    setDraft((d) => ({ ...d, [key]: value }));

  const submit = (e: React.FormEvent) => {
    // The modal is portaled to document.body (see ui/Modal), so it never nests
    // inside the parent <form onSubmit={save}>. stopPropagation() is kept as
    // defense-in-depth in case the modal is ever rendered inline again.
    e.stopPropagation();
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!draft.name.trim()) errs.name = "Product name is required.";
    if (!Number.isFinite(draft.price) || draft.price < 0)
      errs.price = "Price must be a number, 0 or more.";
    if (draft.original_price !== undefined && (!Number.isFinite(draft.original_price) || draft.original_price < 0))
      errs.original_price = "Original price must be a number, 0 or more.";
    if (draft.stock !== undefined && (!Number.isInteger(draft.stock) || draft.stock < 0))
      errs.stock = "Stock must be a whole number, 0 or more.";
    if (draft.image_url && !/^https?:\/\//i.test(draft.image_url.trim()))
      errs.image_url = "Image URL should start with http:// or https://.";
    setErrors(errs);
    if (Object.keys(errs).length > 0) return;
    onSave({
      ...draft,
      name: draft.name.trim(),
      price: Number(draft.price),
      original_price: draft.original_price === undefined ? undefined : Number(draft.original_price),
      currency: draft.currency?.trim() || "BDT",
      description: draft.description?.trim() || undefined,
      category: draft.category?.trim() || undefined,
      brand: draft.brand?.trim() || undefined,
      image_url: draft.image_url?.trim() || undefined,
      stock: draft.stock === undefined ? undefined : Math.floor(Number(draft.stock)),
    });
  };

  const numValue = (v: number | undefined) => (v === undefined ? "" : String(v));

  return (
    <Modal
      open
      onClose={onClose}
      title={initial ? "Edit product" : "Add product"}
      description="This is what the AI sees when recommending products and taking orders."
    >
      <form onSubmit={submit} className="space-y-4">
        <Field label="Product name" error={errors.name ?? null}>
          <Input
            value={draft.name}
            onChange={(e) => set("name", e.target.value)}
            placeholder="e.g. Chrono Steel 42mm"
            autoFocus
          />
        </Field>

        <div className="grid gap-4 sm:grid-cols-3">
          <Field label="Price (৳)" error={errors.price ?? null}>
            <Input
              type="number"
              min={0}
              step="any"
              value={numValue(draft.price)}
              onChange={(e) => set("price", e.target.value === "" ? 0 : Number(e.target.value))}
              placeholder="1250"
            />
          </Field>
          <Field label="Original price (৳)" hint="Optional — shows a discount." error={errors.original_price ?? null}>
            <Input
              type="number"
              min={0}
              step="any"
              value={numValue(draft.original_price)}
              onChange={(e) =>
                set("original_price", e.target.value === "" ? undefined : Number(e.target.value))
              }
              placeholder="1500"
            />
          </Field>
          <Field label="Stock" hint="Optional." error={errors.stock ?? null}>
            <Input
              type="number"
              min={0}
              step={1}
              value={numValue(draft.stock)}
              onChange={(e) =>
                set("stock", e.target.value === "" ? undefined : Number(e.target.value))
              }
              placeholder="10"
            />
          </Field>
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Category">
            <Input
              value={draft.category ?? ""}
              onChange={(e) => set("category", e.target.value)}
              placeholder="e.g. Watches"
            />
          </Field>
          <Field label="Brand">
            <Input
              value={draft.brand ?? ""}
              onChange={(e) => set("brand", e.target.value)}
              placeholder="e.g. Thunder"
            />
          </Field>
        </div>

        <Field label="Image URL" hint="Optional — shown as a thumbnail." error={errors.image_url ?? null}>
          <Input
            type="url"
            value={draft.image_url ?? ""}
            onChange={(e) => set("image_url", e.target.value)}
            placeholder="https://…"
            spellCheck={false}
          />
        </Field>

        <Field label="Description">
          <Textarea
            value={draft.description ?? ""}
            onChange={(e) => set("description", e.target.value)}
            placeholder="Short description the AI can use when selling…"
            className="min-h-[80px]"
          />
        </Field>

        <div className="flex justify-end gap-2 pt-1">
          <Button type="button" variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit">{initial ? "Save changes" : "Add product"}</Button>
        </div>
      </form>
    </Modal>
  );
}

/**
 * Product manager for the manual catalog (config.catalog).
 * Renders the table/cards and add/edit/delete UI; the parent owns
 * persistence (PUT /api/client/product-source with { catalog: [...] }).
 */
export function CatalogManager({ catalog, onChange, onBulkDelete }: CatalogManagerProps) {
  const products = useMemo(() => normalizeCatalog(catalog), [catalog]);
  const [modal, setModal] = useState<{ open: boolean; initial: CatalogProduct | null }>({
    open: false,
    initial: null,
  });
  const [deleting, setDeleting] = useState<CatalogProduct | null>(null);
  const [checked, setChecked] = useState<Set<string>>(new Set());
  const [bulkOpen, setBulkOpen] = useState(false);
  const [bulkBusy, setBulkBusy] = useState(false);

  const save = (product: CatalogProduct) => {
    const exists = products.some((p) => p.id === product.id);
    onChange(exists ? products.map((p) => (p.id === product.id ? product : p)) : [...products, product]);
    setModal({ open: false, initial: null });
  };

  const remove = () => {
    if (!deleting) return;
    onChange(products.filter((p) => p.id !== deleting.id));
    setDeleting(null);
  };

  const toggle = (id: string) => {
    setChecked((s) => {
      const next = new Set(s);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const toggleAll = () => {
    setChecked((s) =>
      s.size === products.length && products.length > 0 ? new Set() : new Set(products.map((p) => p.id))
    );
  };

  const bulkRemove = async () => {
    if (!onBulkDelete) return;
    setBulkBusy(true);
    try {
      await onBulkDelete([...checked]);
      setBulkOpen(false);
      setChecked(new Set());
    } finally {
      setBulkBusy(false);
    }
  };

  const selectable = typeof onBulkDelete === "function";

  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-slate-500">
          {products.length} product{products.length === 1 ? "" : "s"} in this catalog.
        </p>
        <div className="flex items-center gap-2">
          {selectable && products.length > 0 && (
            <label className="flex cursor-pointer items-center gap-1.5 text-sm text-slate-600">
              <input
                type="checkbox"
                checked={checked.size === products.length && products.length > 0}
                onChange={toggleAll}
                aria-label="Select all products"
                className="h-4 w-4 rounded border-slate-300 accent-brand-700"
              />
              Select all
            </label>
          )}
          {selectable && checked.size > 0 && (
            <Button size="sm" variant="danger" onClick={() => setBulkOpen(true)}>
              <Trash2 className="h-4 w-4" aria-hidden />
              Delete {checked.size} selected
            </Button>
          )}
          <Button size="sm" onClick={() => setModal({ open: true, initial: null })}>
            <Plus className="h-4 w-4" aria-hidden />
            Add product
          </Button>
        </div>
      </div>

      <DataTable<CatalogProduct>
        rows={products}
        rowKey={(r) => r.id}
        emptyTitle="No products yet"
        emptyDescription="Add the products you sell — the AI recommends them in chat and takes COD orders for them."
        emptyAction={
          <Button size="sm" onClick={() => setModal({ open: true, initial: null })}>
            <Plus className="h-4 w-4" aria-hidden />
            Add your first product
          </Button>
        }
        columns={[
          ...(selectable
            ? [
                {
                  key: "select",
                  header: "",
                  headerClassName: "w-10",
                  render: (r: CatalogProduct) => (
                    <input
                      type="checkbox"
                      checked={checked.has(r.id)}
                      onChange={() => toggle(r.id)}
                      aria-label={`Select ${r.name || "product"}`}
                      className="h-4 w-4 rounded border-slate-300 accent-brand-700"
                    />
                  ),
                },
              ]
            : []),
          {
            key: "product",
            header: "Product",
            render: (r) => (
              <div className="flex items-center gap-3">
                {r.image_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img
                    src={r.image_url}
                    alt=""
                    className="h-10 w-10 shrink-0 rounded-lg border border-slate-200 object-cover"
                    loading="lazy"
                  />
                ) : (
                  <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-400">
                    <ImageIcon className="h-5 w-5" aria-hidden />
                  </span>
                )}
                <div className="min-w-0">
                  <p className="truncate font-medium text-slate-900">{r.name || "Untitled"}</p>
                  {r.brand && <p className="truncate text-xs text-slate-500">{r.brand}</p>}
                </div>
              </div>
            ),
          },
          {
            key: "category",
            header: "Category",
            render: (r) =>
              r.category ? <Badge tone="neutral">{r.category}</Badge> : <span className="text-slate-400">—</span>,
          },
          {
            key: "price",
            header: "Price",
            render: (r) => (
              <span className="whitespace-nowrap">
                <span className="font-semibold text-slate-900">{formatTaka(r.price)}</span>{" "}
                {r.original_price !== undefined && r.original_price > r.price && (
                  <span className="text-xs text-slate-400 line-through">{formatTaka(r.original_price)}</span>
                )}
              </span>
            ),
          },
          {
            key: "stock",
            header: "Stock",
            render: (r) => <Badge tone={stockTone(r.stock)}>{stockLabel(r.stock)}</Badge>,
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-24",
            render: (r) => (
              <div className="flex justify-end gap-1">
                <button
                  onClick={() => setModal({ open: true, initial: r })}
                  aria-label={`Edit ${r.name}`}
                  className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                >
                  <Pencil className="h-4 w-4" />
                </button>
                <button
                  onClick={() => setDeleting(r)}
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

      {modal.open && (
        <ProductModal
          initial={modal.initial}
          onClose={() => setModal({ open: false, initial: null })}
          onSave={save}
        />
      )}

      <ConfirmDelete
        open={deleting !== null}
        onClose={() => setDeleting(null)}
        onConfirm={remove}
        title="Delete product"
        description={
          deleting
            ? `Remove "${deleting.name}" from the catalog? The AI will stop recommending it.`
            : ""
        }
      />

      <ConfirmDialog
        open={bulkOpen}
        onClose={() => setBulkOpen(false)}
        onConfirm={bulkRemove}
        title="Delete selected products?"
        message={`${checked.size} product${checked.size === 1 ? "" : "s"} will be removed from your catalog. The AI will stop recommending them.`}
        confirmLabel="Delete products"
        danger
        loading={bulkBusy}
      />
    </div>
  );
}
