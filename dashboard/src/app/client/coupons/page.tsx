"use client";

import { useCallback, useEffect, useState } from "react";
import { Pencil, Plus, TicketPercent, Trash2 } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { unwrapKey } from "@/lib/domain";
import { useToast } from "@/components/ui/Toast";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { DataTable } from "@/components/ui/DataTable";
import { Field, Input, Select } from "@/components/ui/Field";
import { Switch } from "@/components/ui/Switch";
import { Modal } from "@/components/ui/Modal";
import { cn } from "@/lib/cn";

interface Coupon {
  id: string;
  code: string;
  type: "percent" | "fixed";
  value: string | number;
  min_order_amount: string | number;
  max_uses: number | null;
  used_count: number;
  per_customer_limit: number;
  starts_at: string | null;
  ends_at: string | null;
  is_active: boolean;
}

interface Redemption {
  id: string;
  customer_phone: string | null;
  amount_discounted: string | number;
  created_at: string;
  order?: { id: string; order_number: string } | null;
}

const emptyForm = {
  code: "",
  type: "percent" as "percent" | "fixed",
  value: "",
  min_order_amount: "",
  max_uses: "",
  per_customer_limit: "1",
  starts_at: "",
  ends_at: "",
  is_active: true,
};

function discountLabel(c: Coupon): string {
  const v = Number(c.value);
  return c.type === "percent" ? `${v}% off` : `৳${v.toLocaleString()} off`;
}

function fmtDate(d: string | null): string {
  if (!d) return "—";
  return new Date(d).toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" });
}

export default function ClientCouponsPage() {
  const toast = useToast();
  const [coupons, setCoupons] = useState<Coupon[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<Coupon | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [deleteTarget, setDeleteTarget] = useState<Coupon | null>(null);
  const [redemptionsFor, setRedemptionsFor] = useState<Coupon | null>(null);
  const [redemptions, setRedemptions] = useState<Redemption[]>([]);
  const [redemptionsLoading, setRedemptionsLoading] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/client/coupons");
      setCoupons(unwrapKey<Coupon>(res, ["data", "coupons"]));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const openCreate = () => {
    setEditing(null);
    setForm(emptyForm);
    setFormError(null);
    setModalOpen(true);
  };

  const openEdit = (c: Coupon) => {
    setEditing(c);
    setForm({
      code: c.code,
      type: c.type,
      value: String(c.value),
      min_order_amount: c.min_order_amount ? String(c.min_order_amount) : "",
      max_uses: c.max_uses ? String(c.max_uses) : "",
      per_customer_limit: String(c.per_customer_limit),
      starts_at: c.starts_at ? c.starts_at.slice(0, 16) : "",
      ends_at: c.ends_at ? c.ends_at.slice(0, 16) : "",
      is_active: c.is_active,
    });
    setFormError(null);
    setModalOpen(true);
  };

  const save = async () => {
    setSaving(true);
    setFormError(null);
    try {
      const body: Record<string, unknown> = {
        code: form.code.trim(),
        type: form.type,
        value: Number(form.value),
        is_active: form.is_active,
        per_customer_limit: Number(form.per_customer_limit) || 1,
      };
      if (form.min_order_amount !== "") body.min_order_amount = Number(form.min_order_amount);
      if (form.max_uses !== "") body.max_uses = Number(form.max_uses);
      if (form.starts_at) body.starts_at = form.starts_at;
      if (form.ends_at) body.ends_at = form.ends_at;
      if (editing) {
        await api(`/api/client/coupons/${editing.id}`, { method: "PUT", body: JSON.stringify(body) });
      } else {
        await api("/api/client/coupons", { method: "POST", body: JSON.stringify(body) });
      }
      setModalOpen(false);
      toast.success(editing ? "Coupon updated." : "Coupon created.");
      await load();
    } catch (e) {
      setFormError(friendlyError(e));
    } finally {
      setSaving(false);
    }
  };

  const confirmDelete = async () => {
    if (!deleteTarget) return;
    try {
      await api(`/api/client/coupons/${deleteTarget.id}`, { method: "DELETE" });
      setDeleteTarget(null);
      toast.success("Coupon deleted.");
      await load();
    } catch (e) {
      const msg = friendlyError(e);
      setError(msg);
      toast.error(msg);
    }
  };

  const toggleActive = async (c: Coupon) => {
    try {
      await api(`/api/client/coupons/${c.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: !c.is_active }),
      });
      toast.success(c.is_active ? "Coupon deactivated." : "Coupon activated.");
      await load();
    } catch (e) {
      const msg = friendlyError(e);
      setError(msg);
      toast.error(msg);
    }
  };

  const openRedemptions = async (c: Coupon) => {
    setRedemptionsFor(c);
    setRedemptions([]);
    setRedemptionsLoading(true);
    try {
      const res = await api<unknown>(`/api/client/coupons/${c.id}/redemptions`);
      setRedemptions(unwrapKey<Redemption>(res, ["data", "redemptions"]));
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setRedemptionsLoading(false);
    }
  };

  const set =
    (k: keyof typeof emptyForm) =>
    (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
      const v = e.target.type === "checkbox" ? (e.target as HTMLInputElement).checked : e.target.value;
      setForm((f) => ({ ...f, [k]: v }) as typeof emptyForm);
    };

  if (loading) return <LoadingPanel />;

  return (
    <div>
      <PageHeader
        title="Coupons"
        description="Discount codes customers can claim in chat. The AI mentions active coupons and validates codes before creating orders."
        actions={
          <Button onClick={openCreate}>
            <Plus className="h-4 w-4" /> New coupon
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      <DataTable<Coupon>
        columns={[
          {
            key: "code",
            header: "Code",
            render: (c) => (
              <span className="inline-flex items-center gap-1.5 rounded-md bg-brand-50 px-2 py-1 font-mono text-sm font-semibold text-brand-800">
                <TicketPercent className="h-3.5 w-3.5" />
                {c.code}
              </span>
            ),
          },
          {
            key: "discount",
            header: "Discount",
            render: (c) => <span className="font-medium">{discountLabel(c)}</span>,
          },
          {
            key: "min",
            header: "Min order",
            render: (c) => (Number(c.min_order_amount) > 0 ? `৳${Number(c.min_order_amount).toLocaleString()}` : "—"),
          },
          {
            key: "uses",
            header: "Uses",
            render: (c) => (
              <button
                className="text-sm text-brand-700 underline-offset-2 hover:underline"
                onClick={() => openRedemptions(c)}
                title="View redemptions"
              >
                {c.used_count}
                {c.max_uses ? ` / ${c.max_uses}` : ""}
              </button>
            ),
          },
          {
            key: "valid",
            header: "Valid",
            render: (c) => (
              <span className="text-sm text-slate-500">
                {fmtDate(c.starts_at)} → {fmtDate(c.ends_at)}
              </span>
            ),
          },
          {
            key: "status",
            header: "Active",
            render: (c) => <Switch checked={c.is_active} onChange={() => toggleActive(c)} aria-label={`Toggle ${c.code}`} />,
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-24",
            render: (c) => (
              <div className="flex items-center gap-1">
                <button
                  onClick={() => openEdit(c)}
                  aria-label={`Edit ${c.code}`}
                  className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-800"
                >
                  <Pencil className="h-4 w-4" />
                </button>
                <button
                  onClick={() => setDeleteTarget(c)}
                  aria-label={`Delete ${c.code}`}
                  className="rounded-lg p-2 text-slate-500 hover:bg-red-50 hover:text-red-600"
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </div>
            ),
          },
        ]}
        rows={coupons}
        rowKey={(c) => c.id}
        emptyTitle="No coupons yet"
        emptyDescription="Create your first coupon code — the AI will offer it to customers in chat."
        emptyAction={
          <Button onClick={openCreate}>
            <Plus className="h-4 w-4" /> New coupon
          </Button>
        }
      />

      {/* Create / edit modal */}
      <Modal
        open={modalOpen}
        onClose={() => setModalOpen(false)}
        title={editing ? `Edit ${editing.code}` : "New coupon"}
        description="Codes are uppercased automatically. Percent is 1–100."
        footer={
          <>
            <Button variant="ghost" onClick={() => setModalOpen(false)}>
              Cancel
            </Button>
            <Button onClick={save} disabled={saving || !form.code.trim() || !form.value}>
              {saving ? "Saving…" : editing ? "Save changes" : "Create coupon"}
            </Button>
          </>
        }
      >
        {formError && <ErrorBanner message={formError} />}
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Code">
            <Input value={form.code} onChange={set("code")} placeholder="EID20" className="font-mono uppercase" />
          </Field>
          <Field label="Type">
            <Select value={form.type} onChange={set("type")}>
              <option value="percent">Percent %</option>
              <option value="fixed">Fixed ৳</option>
            </Select>
          </Field>
          <Field label={form.type === "percent" ? "Value %" : "Value ৳"} hint={form.type === "percent" ? "1–100" : "Taka amount"}>
            <Input type="number" min="0" value={form.value} onChange={set("value")} placeholder="20" />
          </Field>
          <Field label="Min order ৳" hint="Optional">
            <Input type="number" min="0" value={form.min_order_amount} onChange={set("min_order_amount")} placeholder="0" />
          </Field>
          <Field label="Max uses" hint="Blank = unlimited">
            <Input type="number" min="1" value={form.max_uses} onChange={set("max_uses")} placeholder="∞" />
          </Field>
          <Field label="Per-customer limit" hint="How many times one phone number can use it">
            <Input type="number" min="1" value={form.per_customer_limit} onChange={set("per_customer_limit")} />
          </Field>
          <Field label="Starts at" hint="Optional">
            <Input type="datetime-local" value={form.starts_at} onChange={set("starts_at")} />
          </Field>
          <Field label="Ends at" hint="Optional">
            <Input type="datetime-local" value={form.ends_at} onChange={set("ends_at")} />
          </Field>
          <div className="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2.5 sm:col-span-2">
            <span className="text-sm font-medium text-slate-700">Active</span>
            <Switch checked={form.is_active} onChange={(v) => setForm((f) => ({ ...f, is_active: v }))} aria-label="Active" />
          </div>
        </div>
      </Modal>

      {/* Delete confirm */}
      <Modal
        open={!!deleteTarget}
        onClose={() => setDeleteTarget(null)}
        title={`Delete ${deleteTarget?.code}?`}
        description="Redemption history is kept, but the code will stop working immediately."
        footer={
          <>
            <Button variant="ghost" onClick={() => setDeleteTarget(null)}>
              Cancel
            </Button>
            <Button variant="danger" onClick={confirmDelete}>
              Delete
            </Button>
          </>
        }
      />

      {/* Redemptions */}
      <Modal
        open={!!redemptionsFor}
        onClose={() => setRedemptionsFor(null)}
        title={`Redemptions — ${redemptionsFor?.code}`}
        description={redemptionsFor ? `${redemptionsFor.used_count} total uses` : undefined}
      >
        {redemptionsLoading ? (
          <p className="py-6 text-center text-sm text-slate-500">Loading…</p>
        ) : redemptions.length === 0 ? (
          <p className="py-6 text-center text-sm text-slate-500">No redemptions yet.</p>
        ) : (
          <div className="max-h-80 overflow-y-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b border-slate-200 text-left text-xs uppercase text-slate-400">
                  <th className="py-2 pr-2 font-medium">Phone</th>
                  <th className="py-2 pr-2 font-medium">Discount</th>
                  <th className="py-2 pr-2 font-medium">Order</th>
                  <th className="py-2 font-medium">When</th>
                </tr>
              </thead>
              <tbody>
                {redemptions.map((r) => (
                  <tr key={r.id} className="border-b border-slate-100 last:border-0">
                    <td className="py-2 pr-2 font-mono">{r.customer_phone ?? "—"}</td>
                    <td className="py-2 pr-2">৳{Number(r.amount_discounted).toLocaleString()}</td>
                    <td className="py-2 pr-2">{r.order?.order_number ?? "—"}</td>
                    <td className="py-2 text-slate-500">{new Date(r.created_at).toLocaleString()}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Modal>
    </div>
  );
}
