"use client";

import { useCallback, useEffect, useState } from "react";
import { KeyRound, Plus, Power, UserPlus } from "lucide-react";
import {api, friendlyError, displayName} from "@/lib/api";
import { formatDateInTz } from "@/lib/tz";
import { unwrapKey, type AdminUser } from "@/lib/domain";
import { PageHeader } from "@/components/ui/PageHeader";
import { DataTable } from "@/components/ui/DataTable";
import { Badge, statusTone } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select } from "@/components/ui/Field";
import { Modal } from "@/components/ui/Modal";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";

function NewClientModal({ onClose, onCreated }: { onClose: () => void; onCreated: () => void }) {
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [workspaceName, setWorkspaceName] = useState("");
  const [role, setRole] = useState<"client" | "admin">("client");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!name.trim()) errs.name = "Name is required.";
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) errs.email = "Enter a valid email address.";
    if (password.length < 8) errs.password = "Password must be at least 8 characters.";
    if (role === "client" && !workspaceName.trim()) errs.workspaceName = "Workspace name is required for clients.";
    setErrors(errs);
    if (Object.keys(errs).length > 0) return;
    setSaving(true);
    setError(null);
    try {
      await api("/api/admin/users", {
        method: "POST",
        body: JSON.stringify({
          name: name.trim(),
          email: email.trim(),
          password,
          role,
          ...(role === "client" ? { workspace_name: workspaceName.trim() } : {}),
        }),
      });
      onCreated();
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal open onClose={onClose} title="New client" description="Creates the user, their workspace, and a product source.">
      <form onSubmit={submit} className="space-y-4">
        {error && (
          <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
            {error}
          </p>
        )}
        <Field label="Full name" error={errors.name ?? null}>
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Rahim Uddin" autoFocus />
        </Field>
        <Field label="Email address" error={errors.email ?? null}>
          <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="client@company.com" />
        </Field>
        <Field label="Temporary password" hint="At least 8 characters. Share it securely." error={errors.password ?? null}>
          <Input type="password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="••••••••" autoComplete="new-password" />
        </Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Role">
            <Select value={role} onChange={(e) => setRole(e.target.value as "client" | "admin")}>
              <option value="client">Client</option>
              <option value="admin">Admin</option>
            </Select>
          </Field>
          <Field label="Workspace name" hint="The client's store." error={errors.workspaceName ?? null}>
            <Input
              value={workspaceName}
              onChange={(e) => setWorkspaceName(e.target.value)}
              placeholder="e.g. Dhaka Fashion House"
              disabled={role !== "client"}
            />
          </Field>
        </div>
        <div className="flex justify-end gap-2 pt-1">
          <Button type="button" variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" loading={saving}>
            <UserPlus className="h-4 w-4" aria-hidden />
            Create client
          </Button>
        </div>
      </form>
    </Modal>
  );
}

function ResetPasswordModal({ user, onClose }: { user: AdminUser; onClose: () => void }) {
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [fieldError, setFieldError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [done, setDone] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (password.length < 8) {
      setFieldError("Password must be at least 8 characters.");
      return;
    }
    setFieldError(null);
    setSaving(true);
    setError(null);
    try {
      await api(`/api/admin/users/${user.id}`, {
        method: "PUT",
        body: JSON.stringify({ password }),
      });
      setDone(true);
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal open onClose={onClose} title={`Reset password — ${user.name}`} description={user.email}>
      {done ? (
        <div>
          <p className="rounded-lg bg-emerald-50 p-3 text-sm font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200" role="status">
            Password updated. Share the new password with {user.name} securely.
          </p>
          <div className="mt-4 flex justify-end">
            <Button variant="secondary" onClick={onClose}>
              Done
            </Button>
          </div>
        </div>
      ) : (
        <form onSubmit={submit} className="space-y-4">
          {error && (
            <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
              {error}
            </p>
          )}
          <Field label="New password" hint="At least 8 characters." error={fieldError}>
            <Input
              type="password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              placeholder="••••••••"
              autoComplete="new-password"
              autoFocus
            />
          </Field>
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={onClose}>
              Cancel
            </Button>
            <Button type="submit" loading={saving}>
              Set new password
            </Button>
          </div>
        </form>
      )}
    </Modal>
  );
}

export default function AdminUsersPage() {
  const [rows, setRows] = useState<AdminUser[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);
  const [resetting, setResetting] = useState<AdminUser | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [rowError, setRowError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/admin/users");
      setRows(unwrapKey<AdminUser>(res, ["users"]));
    } catch (e) {
      setError(friendlyError(e));
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const toggleActive = async (user: AdminUser) => {
    const next = !(user.is_active !== false);
    setBusyId(user.id);
    setRowError(null);
    try {
      await api(`/api/admin/users/${user.id}`, {
        method: "PUT",
        body: JSON.stringify({ is_active: next }),
      });
      setRows((rs) => rs.map((r) => (r.id === user.id ? { ...r, is_active: next } : r)));
    } catch (e) {
      setRowError(friendlyError(e));
    } finally {
      setBusyId(null);
    }
  };

  if (loading) return <LoadingPanel label="Loading users…" />;

  return (
    <>
      <PageHeader
        title="Users"
        description="Client and admin accounts on Thunder Bot."
        actions={
          <Button onClick={() => setCreating(true)}>
            <Plus className="h-4 w-4" aria-hidden />
            New client
          </Button>
        }
      />

      {error && <ErrorBanner message={error} onRetry={load} />}
      {rowError && (
        <p className="mb-6 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {rowError}
        </p>
      )}

      <DataTable<AdminUser>
        rows={rows}
        rowKey={(r) => r.id}
        emptyTitle="No users yet"
        emptyDescription="Create your first client to onboard a store."
        columns={[
          {
            key: "user",
            header: "User",
            render: (r) => (
              <div className="leading-tight">
                <p className="font-medium text-slate-900">{displayName(r.name)}</p>
                <p className="text-xs text-slate-500">{r.email}</p>
              </div>
            ),
          },
          {
            key: "role",
            header: "Role",
            render: (r) => <Badge tone={statusTone(r.role)}>{r.role === "admin" ? "Admin" : "Client"}</Badge>,
          },
          {
            key: "workspace",
            header: "Workspace",
            render: (r) => displayName(r.workspace_name, r.workspace_id ? String(r.workspace_id) : "—"),
          },
          {
            key: "status",
            header: "Status",
            render: (r) => (
              <Badge tone={r.is_active !== false ? "success" : "neutral"}>
                {r.is_active !== false ? "Active" : "Deactivated"}
              </Badge>
            ),
          },
          {
            key: "created",
            header: "Created",
            render: (r) => <span className="whitespace-nowrap text-slate-500">{formatDateInTz(r.created_at)}</span>,
          },
          {
            key: "actions",
            header: "",
            headerClassName: "w-28",
            render: (r) => (
              <div className="flex justify-end gap-1">
                <button
                  onClick={() => setResetting(r)}
                  aria-label={`Reset password for ${r.name}`}
                  title="Reset password"
                  className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                >
                  <KeyRound className="h-4 w-4" />
                </button>
                <button
                  onClick={() => toggleActive(r)}
                  disabled={busyId === r.id}
                  aria-label={r.is_active !== false ? `Deactivate ${r.name}` : `Activate ${r.name}`}
                  title={r.is_active !== false ? "Deactivate" : "Activate"}
                  className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 disabled:opacity-50"
                >
                  <Power className="h-4 w-4" />
                </button>
              </div>
            ),
          },
        ]}
      />

      {creating && (
        <NewClientModal
          onClose={() => setCreating(false)}
          onCreated={() => {
            setCreating(false);
            load();
          }}
        />
      )}
      {resetting && <ResetPasswordModal user={resetting} onClose={() => setResetting(null)} />}
    </>
  );
}
