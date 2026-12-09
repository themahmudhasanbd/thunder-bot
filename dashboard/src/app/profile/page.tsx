"use client";

import { useCallback, useEffect, useState } from "react";
import { CheckCircle2, Copy, KeyRound, Plus, ShieldCheck, Trash2 } from "lucide-react";
import { api, friendlyError, type User } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { useToast } from "@/components/ui/Toast";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { Field, Input, Select } from "@/components/ui/Field";
import { DataTable } from "@/components/ui/DataTable";
import { Badge } from "@/components/ui/Badge";
import { Modal, ConfirmDialog } from "@/components/ui/Modal";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { formatDateInTz } from "@/lib/tz";

interface ApiToken {
  id: string | number;
  name?: string;
  last_used_at?: string | null;
  expires_at?: string | null;
  created_at?: string;
  [key: string]: unknown;
}

/* ------------------------------------------------------------------ */
/* Profile details                                                     */
/* ------------------------------------------------------------------ */

function ProfileCard() {
  const { user, setUser } = useAuth();
  const toast = useToast();
  const [name, setName] = useState(user?.name ?? "");
  const [email, setEmail] = useState(user?.email ?? "");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    const trimmedEmail = email.trim();
    if (trimmedEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmedEmail)) {
      setError("That email address doesn't look valid.");
      return;
    }
    setSaving(true);
    try {
      const res = await api<{ user: User }>("/api/auth/profile", {
        method: "PUT",
        body: JSON.stringify({ name: name.trim(), email: trimmedEmail }),
      });
      if (res.user) setUser(res.user);
      toast.success("Profile updated.");
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-6">
      <h2 className="text-sm font-semibold text-slate-900">Profile</h2>
      <p className="mt-0.5 text-sm text-slate-500">Your name and email across the dashboard.</p>
      <form onSubmit={save} className="mt-4 space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Name">
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="Your name" />
          </Field>
          <Field label="Email address">
            <Input
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="you@company.com"
            />
          </Field>
        </div>
        {error && (
          <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
            {error}
          </p>
        )}
        <div className="flex justify-end">
          <Button type="submit" loading={saving}>
            Save profile
          </Button>
        </div>
      </form>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Password                                                            */
/* ------------------------------------------------------------------ */

function PasswordCard() {
  const toast = useToast();
  const [current, setCurrent] = useState("");
  const [next, setNext] = useState("");
  const [confirm, setConfirm] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    if (next.length < 8) {
      setError("Use at least 8 characters for your new password.");
      return;
    }
    if (next !== confirm) {
      setError("The two new passwords don't match.");
      return;
    }
    setSaving(true);
    try {
      await api("/api/auth/password", {
        method: "POST",
        body: JSON.stringify({
          current_password: current,
          new_password: next,
          new_password_confirmation: confirm,
        }),
      });
      setCurrent("");
      setNext("");
      setConfirm("");
      toast.success("Password changed.");
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-6">
      <h2 className="text-sm font-semibold text-slate-900">Password</h2>
      <p className="mt-0.5 text-sm text-slate-500">Change the password you sign in with.</p>
      <form onSubmit={save} className="mt-4 space-y-4">
        <Field label="Current password">
          <Input
            type="password"
            autoComplete="current-password"
            required
            value={current}
            onChange={(e) => setCurrent(e.target.value)}
            placeholder="••••••••"
          />
        </Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="New password" hint="At least 8 characters.">
            <Input
              type="password"
              autoComplete="new-password"
              required
              value={next}
              onChange={(e) => setNext(e.target.value)}
              placeholder="••••••••"
            />
          </Field>
          <Field label="Confirm new password">
            <Input
              type="password"
              autoComplete="new-password"
              required
              value={confirm}
              onChange={(e) => setConfirm(e.target.value)}
              placeholder="••••••••"
            />
          </Field>
        </div>
        {error && (
          <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
            {error}
          </p>
        )}
        <div className="flex justify-end">
          <Button type="submit" loading={saving}>
            Change password
          </Button>
        </div>
      </form>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Two-factor authentication                                           */
/* ------------------------------------------------------------------ */

interface SetupResponse {
  otpauth_uri?: string;
  qr_svg?: string;
  backup_codes?: string[];
}

function TwoFaCard() {
  const { user, setUser } = useAuth();
  const toast = useToast();
  const [enabled, setEnabled] = useState(Boolean(user?.two_factor_enabled));
  const [setup, setSetup] = useState<SetupResponse | null>(null);
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [disableOpen, setDisableOpen] = useState(false);
  const [disableCode, setDisableCode] = useState("");
  const [regenOpen, setRegenOpen] = useState(false);
  const [newCodes, setNewCodes] = useState<string[] | null>(null);

  useEffect(() => {
    setEnabled(Boolean(user?.two_factor_enabled));
  }, [user?.two_factor_enabled]);

  const markEnabled = (v: boolean) => {
    setEnabled(v);
    if (user) setUser({ ...user, two_factor_enabled: v });
  };

  const startSetup = async () => {
    setBusy(true);
    setError(null);
    try {
      const res = await api<SetupResponse>("/api/auth/2fa/setup", { method: "POST" });
      setSetup(res);
      setCode("");
    } catch (e) {
      const msg = friendlyError(e);
      // Backend may answer 409 when 2FA is already on — treat as enabled.
      if (/already/i.test(msg)) markEnabled(true);
      else setError(msg);
    } finally {
      setBusy(false);
    }
  };

  const confirmSetup = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await api("/api/auth/2fa/confirm", {
        method: "POST",
        body: JSON.stringify({ code: code.trim() }),
      });
      setSetup(null);
      setCode("");
      markEnabled(true);
      toast.success("Two-factor authentication is on.");
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setBusy(false);
    }
  };

  const disable = async () => {
    setBusy(true);
    setError(null);
    try {
      await api("/api/auth/2fa/disable", {
        method: "POST",
        body: JSON.stringify({ code: disableCode.trim() }),
      });
      setDisableOpen(false);
      setDisableCode("");
      markEnabled(false);
      toast.success("Two-factor authentication is off.");
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setBusy(false);
    }
  };

  const regenerate = async () => {
    setBusy(true);
    setError(null);
    try {
      const res = await api<{ backup_codes?: string[] }>("/api/auth/2fa/backup-codes/regenerate", {
        method: "POST",
      });
      setNewCodes(res.backup_codes ?? []);
      setRegenOpen(false);
      toast.success("New backup codes generated.");
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setBusy(false);
    }
  };

  const copy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text);
      toast.success("Copied to clipboard.");
    } catch {
      toast.error("Couldn't copy — select and copy manually.");
    }
  };

  const codesBlock = (codes: string[]) => (
    <div className="rounded-lg bg-slate-950 p-4">
      <div className="grid grid-cols-2 gap-2 font-mono text-sm text-emerald-300">
        {codes.map((c) => (
          <span key={c} className="select-all">
            {c}
          </span>
        ))}
      </div>
    </div>
  );

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-6">
      <div className="flex items-center justify-between gap-4">
        <div>
          <h2 className="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <ShieldCheck className="h-4 w-4 text-slate-400" aria-hidden />
            Two-factor authentication
          </h2>
          <p className="mt-0.5 text-sm text-slate-500">
            Extra protection: a 6-digit code from your authenticator app at sign-in.
          </p>
        </div>
        <Badge tone={enabled ? "success" : "neutral"}>{enabled ? "On" : "Off"}</Badge>
      </div>

      {error && (
        <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
          {error}
        </p>
      )}

      {!enabled && !setup && (
        <div className="mt-4">
          <Button onClick={startSetup} loading={busy}>
            Enable two-factor authentication
          </Button>
        </div>
      )}

      {!enabled && setup && (
        <form onSubmit={confirmSetup} className="mt-4 space-y-4">
          <div>
            <p className="mb-2 text-sm font-medium text-slate-700">
              1. Scan this with your authenticator app
            </p>
            {setup.qr_svg ? (
              <div
                className="inline-block rounded-lg border border-slate-200 bg-white p-2"
                // The backend renders the QR as SVG markup.
                dangerouslySetInnerHTML={{ __html: setup.qr_svg }}
              />
            ) : (
              <p className="text-sm text-slate-500">
                No QR image returned — add this URI to your authenticator app manually:
              </p>
            )}
            {setup.otpauth_uri && (
              <button
                type="button"
                onClick={() => copy(setup.otpauth_uri ?? "")}
                className="mt-2 block max-w-full truncate font-mono text-xs text-brand-700 hover:underline"
                title="Copy setup URI"
              >
                {setup.otpauth_uri}
              </button>
            )}
          </div>
          {(setup.backup_codes ?? []).length > 0 && (
            <div>
              <div className="mb-2 flex items-center justify-between">
                <p className="text-sm font-medium text-slate-700">
                  2. Save these backup codes <span className="font-normal text-slate-500">(shown once)</span>
                </p>
                <button
                  type="button"
                  onClick={() => copy((setup.backup_codes ?? []).join("\n"))}
                  className="inline-flex items-center gap-1 text-xs font-medium text-brand-700 hover:text-brand-800"
                >
                  <Copy className="h-3.5 w-3.5" aria-hidden /> Copy
                </button>
              </div>
              {codesBlock(setup.backup_codes ?? [])}
            </div>
          )}
          <Field label="3. Enter the 6-digit code to confirm">
            <Input
              inputMode="numeric"
              autoComplete="one-time-code"
              required
              value={code}
              onChange={(e) => setCode(e.target.value)}
              placeholder="123456"
              className="max-w-xs text-center font-mono text-lg tracking-[0.3em]"
            />
          </Field>
          <div className="flex gap-2">
            <Button type="button" variant="secondary" onClick={() => setSetup(null)}>
              Cancel
            </Button>
            <Button type="submit" loading={busy}>
              Confirm & enable
            </Button>
          </div>
        </form>
      )}

      {enabled && (
        <div className="mt-4 flex flex-wrap gap-2">
          <Button variant="secondary" onClick={() => { setNewCodes(null); setRegenOpen(true); }}>
            <KeyRound className="h-4 w-4" aria-hidden />
            Regenerate backup codes
          </Button>
          <Button
            variant="secondary"
            onClick={() => { setDisableCode(""); setDisableOpen(true); }}
            className="text-red-600 ring-red-200 hover:bg-red-50 hover:text-red-700"
          >
            <Trash2 className="h-4 w-4" aria-hidden />
            Disable 2FA
          </Button>
        </div>
      )}

      {newCodes && (
        <div className="mt-4">
          <div className="mb-2 flex items-center justify-between">
            <p className="text-sm font-medium text-slate-700">
              New backup codes <span className="font-normal text-slate-500">(shown once — old ones no longer work)</span>
            </p>
            <button
              type="button"
              onClick={() => copy(newCodes.join("\n"))}
              className="inline-flex items-center gap-1 text-xs font-medium text-brand-700 hover:text-brand-800"
            >
              <Copy className="h-3.5 w-3.5" aria-hidden /> Copy
            </button>
          </div>
          {codesBlock(newCodes)}
        </div>
      )}

      {/* Disable dialog (needs a code field, so it uses Modal directly). */}
      <Modal
        open={disableOpen}
        onClose={() => setDisableOpen(false)}
        title="Disable two-factor authentication?"
        description="Your account will be protected by password alone. Enter your current authenticator code to confirm."
        footer={
          <>
            <Button variant="secondary" onClick={() => setDisableOpen(false)} disabled={busy}>
              Cancel
            </Button>
            <Button variant="danger" onClick={disable} loading={busy} disabled={!disableCode.trim()}>
              Disable 2FA
            </Button>
          </>
        }
      >
        <Field label="Current authenticator code">
          <Input
            inputMode="numeric"
            autoComplete="one-time-code"
            value={disableCode}
            onChange={(e) => setDisableCode(e.target.value)}
            placeholder="123456"
            className="max-w-xs text-center font-mono text-lg tracking-[0.3em]"
            autoFocus
          />
        </Field>
      </Modal>

      <Modal
        open={regenOpen}
        onClose={() => setRegenOpen(false)}
        title="Regenerate backup codes?"
        description="Your existing backup codes will stop working immediately."
        footer={
          <>
            <Button variant="secondary" onClick={() => setRegenOpen(false)} disabled={busy}>
              Cancel
            </Button>
            <Button onClick={regenerate} loading={busy}>
              Regenerate
            </Button>
          </>
        }
      />
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Personal API tokens                                                 */
/* ------------------------------------------------------------------ */

const EXPIRY_OPTIONS = [
  { value: "", label: "No expiry" },
  { value: "7", label: "7 days" },
  { value: "30", label: "30 days" },
  { value: "90", label: "90 days" },
  { value: "365", label: "1 year" },
];

function TokensCard() {
  const toast = useToast();
  const [tokens, setTokens] = useState<ApiToken[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [createOpen, setCreateOpen] = useState(false);
  const [name, setName] = useState("");
  const [expiry, setExpiry] = useState("90");
  const [abilities, setAbilities] = useState<string[]>(["mcp:read"]);
  const [creating, setCreating] = useState(false);
  const [createError, setCreateError] = useState<string | null>(null);
  const [newToken, setNewToken] = useState<string | null>(null);
  const [revoking, setRevoking] = useState<ApiToken | null>(null);
  const [revokeBusy, setRevokeBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api<unknown>("/api/auth/tokens");
      const list = Array.isArray(res)
        ? (res as ApiToken[])
        : (((res as Record<string, unknown>).tokens as ApiToken[] | undefined) ?? []);
      setTokens(list);
    } catch (e) {
      setError(friendlyError(e));
      setTokens([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    setCreating(true);
    setCreateError(null);
    try {
      const body: Record<string, unknown> = { name: name.trim() || "API token" };
      if (expiry) body.expires_in_days = Number(expiry);
      body.abilities = abilities.length > 0 ? abilities : ["mcp:read"];
      const res = await api<{ token?: string } & Record<string, unknown>>("/api/auth/tokens", {
        method: "POST",
        body: JSON.stringify(body),
      });
      setNewToken(res.token ?? null);
      setCreateOpen(false);
      setName("");
      setAbilities(["mcp:read"]);
      toast.success("Token created — copy it now, it won't be shown again.");
      await load();
    } catch (err) {
      setCreateError(friendlyError(err));
    } finally {
      setCreating(false);
    }
  };

  const revoke = async () => {
    if (!revoking) return;
    setRevokeBusy(true);
    try {
      await api(`/api/auth/tokens/${revoking.id}`, { method: "DELETE" });
      setRevoking(null);
      toast.success("Token revoked.");
      await load();
    } catch (e) {
      toast.error(friendlyError(e));
      setRevokeBusy(false);
    }
  };

  const copy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text);
      toast.success("Copied to clipboard.");
    } catch {
      toast.error("Couldn't copy — select and copy manually.");
    }
  };

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-6">
      <div className="flex items-center justify-between gap-4">
        <div>
          <h2 className="text-sm font-semibold text-slate-900">Personal API tokens</h2>
          <p className="mt-0.5 text-sm text-slate-500">
            Tokens for scripts and integrations. They act as you — keep them secret.
          </p>
        </div>
        <Button size="sm" onClick={() => { setNewToken(null); setCreateOpen(true); }}>
          <Plus className="h-4 w-4" aria-hidden />
          New token
        </Button>
      </div>

      {newToken && (
        <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4" role="status">
          <p className="flex items-center gap-1.5 text-sm font-semibold text-amber-900">
            <CheckCircle2 className="h-4 w-4" aria-hidden />
            Copy your token now — it won&apos;t be shown again.
          </p>
          <div className="mt-2 flex items-center gap-2">
            <code className="min-w-0 flex-1 truncate rounded-lg bg-white px-3 py-2 font-mono text-sm text-slate-900 ring-1 ring-inset ring-amber-200">
              {newToken}
            </code>
            <Button size="sm" variant="secondary" onClick={() => copy(newToken)}>
              <Copy className="h-4 w-4" aria-hidden />
              Copy
            </Button>
          </div>
        </div>
      )}

      <div className="mt-4">
        {error && <ErrorBanner message={error} onRetry={load} />}
        {!error && (
          <DataTable<ApiToken>
            loading={loading}
            rows={tokens}
            rowKey={(r) => r.id}
            emptyTitle="No API tokens"
            emptyDescription="Create one to let a script or integration talk to the Thunder Bot API as you."
            columns={[
              {
                key: "name",
                header: "Name",
                render: (r) => <span className="font-medium text-slate-900">{String(r.name ?? "—")}</span>,
              },
              {
                key: "abilities",
                header: "Abilities",
                render: (r) => (
                  <span className="flex flex-wrap gap-1">
                    {((r.abilities as string[] | undefined) ?? []).map((a) => (
                      <span
                        key={String(a)}
                        className={
                          String(a) === "mcp:write"
                            ? "rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800"
                            : "rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600"
                        }
                      >
                        {String(a)}
                      </span>
                    ))}
                    {typeof r.mcp_daily_budget === "number" && (
                      <span className="rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800" title="Max MCP tool calls per day">
                        {Number(r.mcp_daily_budget).toLocaleString()}/day
                      </span>
                    )}
                  </span>
                ),
              },
              {
                key: "last_used",
                header: "Last used",
                render: (r) => (
                  <span className="whitespace-nowrap text-slate-500">
                    {r.last_used_at ? formatDateInTz(String(r.last_used_at)) : "Never"}
                  </span>
                ),
              },
              {
                key: "expires",
                header: "Expires",
                render: (r) => (
                  <span className="whitespace-nowrap text-slate-500">
                    {r.expires_at ? formatDateInTz(String(r.expires_at)) : "Never"}
                  </span>
                ),
              },
              {
                key: "created",
                header: "Created",
                render: (r) => (
                  <span className="whitespace-nowrap text-slate-500">
                    {r.created_at ? formatDateInTz(String(r.created_at)) : "—"}
                  </span>
                ),
              },
              {
                key: "actions",
                header: "",
                headerClassName: "w-16",
                render: (r) => (
                  <div className="flex justify-end">
                    <button
                      onClick={() => setRevoking(r)}
                      aria-label={`Revoke ${String(r.name ?? "token")}`}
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
      </div>

      <Modal
        open={createOpen}
        onClose={() => setCreateOpen(false)}
        title="New API token"
        description="Give it a name so you remember what it's for."
      >
        <form onSubmit={create} className="space-y-4">
          <Field label="Token name">
            <Input
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="e.g. nightly export script"
              autoFocus
            />
          </Field>
          <Field label="Expires" hint="Tokens stop working after this long.">
            <Select value={expiry} onChange={(e) => setExpiry(e.target.value)}>
              {EXPIRY_OPTIONS.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Abilities" hint="What this token is allowed to do. MCP clients (Claude, Cursor) need mcp:read at minimum.">
            <div className="space-y-2">
              {[
                {
                  value: "mcp:read",
                  title: "Read store data",
                  desc: "Lets an AI assistant or script read your products, orders, conversations, analytics and billing.",
                },
                {
                  value: "mcp:write",
                  title: "Make changes",
                  desc: "Also lets it create coupons, schedule broadcasts, update products and orders, and reply to customers. Only enable for assistants you supervise.",
                },
              ].map((opt) => (
                <label
                  key={opt.value}
                  className="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-200 p-3 hover:border-slate-300"
                >
                  <input
                    type="checkbox"
                    className="mt-0.5 h-4 w-4 accent-slate-900"
                    checked={abilities.includes(opt.value)}
                    onChange={(e) =>
                      setAbilities((prev) =>
                        e.target.checked
                          ? [...prev, opt.value]
                          : prev.filter((a) => a !== opt.value)
                      )
                    }
                  />
                  <span>
                    <span className="block text-sm font-medium text-slate-900">
                      {opt.title} <code className="text-xs text-slate-500">{opt.value}</code>
                    </span>
                    <span className="block text-xs text-slate-500">{opt.desc}</span>
                  </span>
                </label>
              ))}
            </div>
          </Field>
          {createError && (
            <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700 ring-1 ring-inset ring-red-100" role="alert">
              {createError}
            </p>
          )}
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={() => setCreateOpen(false)} disabled={creating}>
              Cancel
            </Button>
            <Button type="submit" loading={creating}>
              Create token
            </Button>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        open={revoking !== null}
        onClose={() => setRevoking(null)}
        onConfirm={revoke}
        title="Revoke token?"
        message={
          revoking
            ? `“${String(revoking.name ?? "token")}” will stop working immediately. Anything using it breaks.`
            : ""
        }
        confirmLabel="Revoke token"
        danger
        loading={revokeBusy}
      />
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* Page                                                                */
/* ------------------------------------------------------------------ */

export default function ProfilePage() {
  const { ready, user } = useAuth();

  if (!ready || !user) return <LoadingPanel label="Loading profile…" />;

  return (
    <div className="max-w-2xl space-y-6">
      <PageHeader
        title="My profile"
        description="Your account, sign-in security, and API access."
      />
      <ProfileCard />
      <PasswordCard />
      <TwoFaCard />
      <TokensCard />
    </div>
  );
}
