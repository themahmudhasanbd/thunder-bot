"use client";

import { useCallback, useEffect, useState } from "react";
import { Pencil, Plus, Trash2 } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { unwrapKey } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { DataTable } from "@/components/ui/DataTable";
import { Field, Input, Select, Textarea } from "@/components/ui/Field";
import { Switch } from "@/components/ui/Switch";
import { Modal, ConfirmDelete } from "@/components/ui/Modal";
import { cn } from "@/lib/cn";

interface PlanLimits {
  messages_per_month: number | null;
  conversations_per_month: number | null;
  ai_tokens_per_month: number | null;
  max_products: number | null;
  max_pages: number | null;
}

interface Plan {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  price_monthly: string | number;
  currency: string;
  limits: PlanLimits;
  is_active: boolean;
}

const LIMIT_FIELDS: { key: keyof PlanLimits; label: string; hint: string }[] = [
  { key: "messages_per_month", label: "Messages / month", hint: "Total inbound+outbound messages" },
  { key: "conversations_per_month", label: "Conversations / month", hint: "New conversations started" },
  { key: "ai_tokens_per_month", label: "AI tokens / month", hint: "Total AI tokens consumed" },
  { key: "max_products", label: "Max products", hint: "Catalog size cap" },
  { key: "max_pages", label: "Max pages", hint: "Connected Facebook pages" },
];

const emptyForm = {
  name: "",
  price_monthly: "",
  description: "",
  messages_per_month: "",
  conversations_per_month: "",
  ai_tokens_per_month: "",
  max_products: "",
  max_pages: "",
  is_active: true,
};

function numOrNull(v: string): number | null {
  const t = v.trim();
  if (t === "") return null;
  const n = Number(t);
  return Number.isFinite(n) && n >= 0 ? Math.floor(n) : null;
}

function limitLabel(v: number | null): string {
  return v === null || v === undefined ? "∞" : v.toLocaleString();
}

export default function AdminPlansPage() {
  const [plans, setPlans] = useState<Plan[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<Plan | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState<Plan | null>(null);
  const [deleteBusy, setDeleteBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/admin/plans");
      setPlans(unwrapKey<Plan>(res, ["plans"]));
    } catch (e) {
      setError(friendlyError(e));
      setPlans([]);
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

  const openEdit = (p: Plan) => {
    setEditing(p);
    setForm({
      name: p.name,
      price_monthly: String(p.price_monthly),
      description: p.description ?? "",
      messages_per_month: p.limits?.messages_per_month?.toString() ?? "",
      conversations_per_month: p.limits?.conversations_per_month?.toString() ?? "",
      ai_tokens_per_month: p.limits?.ai_tokens_per_month?.toString() ?? "",
      max_products: p.limits?.max_products?.toString() ?? "",
      max_pages: p.limits?.max_pages?.toString() ?? "",
      is_active: p.is_active,
    });
    setFormError(null);
    setModalOpen(true);
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setSaving(true);
    try {
      const body = {
        name: form.name.trim(),
        price_monthly: Number(form.price_monthly) || 0,
        description: form.description.trim() || null,
        limits: {
          messages_per_month: numOrNull(form.messages_per_month),
          conversations_per_month: numOrNull(form.conversations_per_month),
          ai_tokens_per_month: numOrNull(form.ai_tokens_per_month),
          max_products: numOrNull(form.max_products),
          max_pages: numOrNull(form.max_pages),
        },
        is_active: form.is_active,
      };
      if (editing) {
        await api(`/api/admin/plans/${editing.id}`, { method: "PUT", body: JSON.stringify(body) });
      } else {
        await api("/api/admin/plans", { method: "POST", body: JSON.stringify(body) });
      }
      setModalOpen(false);
      await load();
    } catch (err) {
      setFormError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  const toggleActive = async (p: Plan) => {
    try {
      await api(`/api/admin/plans/${p.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: !p.is_active }),
      });
      await load();
    } catch (err) {
      setError(friendlyError(err));
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;
    setDeleteBusy(true);
    try {
      await api(`/api/admin/plans/${deleting.id}`, { method: "DELETE" });
      setDeleting(null);
      await load();
    } catch (err) {
      setError(friendlyError(err));
      setDeleting(null);
    } finally {
      setDeleteBusy(false);
    }
  };

  return (
    <>
      <PageHeader
        title="Plans"
        description="Pricing plans clients subscribe to. Limits are enforced per workspace per month."
        actions={
          <Button onClick={openCreate}>
            <Plus className="h-4 w-4" aria-hidden />
            New plan
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading plans…" />
      ) : (
        <DataTable<Plan>
          rows={plans}
          rowKey={(r) => r.id}
          emptyTitle="No plans yet"
          emptyDescription="Create your first pricing plan to start billing workspaces."
          emptyAction={
            <Button onClick={openCreate}>
              <Plus className="h-4 w-4" aria-hidden />
              New plan
            </Button>
          }
          columns={[
            {
              key: "name",
              header: "Plan",
              render: (p) => (
                <div>
                  <div className="font-medium text-slate-900">{p.name}</div>
                  <div className="font-mono text-xs text-slate-400">{p.slug}</div>
                </div>
              ),
            },
            {
              key: "price",
              header: "Price / mo",
              render: (p) => (
                <span className="font-medium text-slate-900">
                  ৳{Number(p.price_monthly).toLocaleString()}
                </span>
              ),
            },
            {
              key: "messages",
              header: "Messages",
              render: (p) => limitLabel(p.limits?.messages_per_month ?? null),
            },
            {
              key: "conversations",
              header: "Conversations",
              render: (p) => limitLabel(p.limits?.conversations_per_month ?? null),
            },
            {
              key: "tokens",
              header: "AI tokens",
              render: (p) => limitLabel(p.limits?.ai_tokens_per_month ?? null),
            },
            {
              key: "products",
              header: "Products",
              render: (p) => limitLabel(p.limits?.max_products ?? null),
            },
            {
              key: "pages",
              header: "Pages",
              render: (p) => limitLabel(p.limits?.max_pages ?? null),
            },
            {
              key: "active",
              header: "Active",
              render: (p) => (
                <Switch
                  checked={p.is_active}
                  onChange={() => toggleActive(p)}
                  aria-label={`Toggle ${p.name}`}
                />
              ),
            },
            {
              key: "actions",
              header: "",
              headerClassName: "w-20",
              render: (p) => (
                <div className="flex items-center gap-1">
                  <button
                    onClick={() => openEdit(p)}
                    aria-label={`Edit ${p.name}`}
                    className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                  >
                    <Pencil className="h-4 w-4" />
                  </button>
                  <button
                    onClick={() => setDeleting(p)}
                    aria-label={`Delete ${p.name}`}
                    className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
                  >
                    <Trash2 className="h-4 w-4" />
                  </button>
                </div>
              ),
            },
          ]}
        />
      )}

      <Modal
        open={modalOpen}
        onClose={() => setModalOpen(false)}
        title={editing ? `Edit ${editing.name}` : "New plan"}
      >
        <form onSubmit={save} className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Plan name">
              <Input
                value={form.name}
                onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))}
                placeholder="e.g. Growth"
                required
                autoFocus
              />
            </Field>
            <Field label="Price / month (৳)">
              <Input
                type="number"
                min="0"
                step="1"
                value={form.price_monthly}
                onChange={(e) => setForm((f) => ({ ...f, price_monthly: e.target.value }))}
                placeholder="1500"
                required
              />
            </Field>
          </div>
          <Field label="Description">
            <Textarea
              value={form.description}
              onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
              placeholder="Who is this plan for?"
              rows={2}
            />
          </Field>
          <div>
            <p className="mb-2 text-sm font-medium text-slate-700">
              Monthly limits <span className="font-normal text-slate-400">(blank = unlimited)</span>
            </p>
            <div className="grid gap-4 sm:grid-cols-2">
              {LIMIT_FIELDS.map((lf) => (
                <Field key={lf.key} label={lf.label} hint={lf.hint}>
                  <Input
                    type="number"
                    min="0"
                    step="1"
                    value={form[lf.key]}
                    onChange={(e) =>
                      setForm((f) => ({ ...f, [lf.key]: e.target.value }))
                    }
                    placeholder="∞"
                  />
                </Field>
              ))}
            </div>
          </div>
          <div className="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2.5">
            <span className="text-sm font-medium text-slate-700">Active</span>
            <Switch
              checked={form.is_active}
              onChange={(v) => setForm((f) => ({ ...f, is_active: v }))}
              aria-label="Active"
            />
          </div>
          {formError && (
            <p className="text-sm text-red-600" role="alert">
              {formError}
            </p>
          )}
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={() => setModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" loading={saving} disabled={!form.name.trim()}>
              {editing ? "Save changes" : "Create plan"}
            </Button>
          </div>
        </form>
      </Modal>

      <ConfirmDelete
        open={deleting !== null}
        onClose={() => setDeleting(null)}
        onConfirm={confirmDelete}
        deleting={deleteBusy}
        title={`Delete “${deleting?.name ?? ""}”?`}
        description="Workspaces on this plan will keep their subscription record, but the plan itself will be removed."
      />
    </>
  );
}
