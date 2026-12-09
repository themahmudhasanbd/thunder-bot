"use client";

import { useCallback, useEffect, useState } from "react";
import { Truck } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { PageHeader } from "@/components/ui/PageHeader";
import { Button } from "@/components/ui/Button";
import { ErrorBanner } from "@/components/ErrorBanner";
import { LoadingPanel } from "@/components/ui/Spinner";
import { Badge } from "@/components/ui/Badge";
import { Field, Input } from "@/components/ui/Field";
import { Switch } from "@/components/ui/Switch";
import { cn } from "@/lib/cn";

interface FieldDef {
  key: string;
  label: string;
  type: string;
  hint?: string;
}

interface ProviderDef {
  name: string;
  label: string;
  credential_fields: FieldDef[];
  setting_fields: FieldDef[];
}

interface CourierConfig {
  id: string;
  provider: string;
  is_active: boolean;
  is_default: boolean;
  settings: Record<string, string>;
  has_credentials: boolean;
}

interface LookupItem {
  id: string | number | null;
  label: string;
}

export default function ClientCouriersPage() {
  const [providers, setProviders] = useState<ProviderDef[]>([]);
  const [configs, setConfigs] = useState<CourierConfig[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [openProvider, setOpenProvider] = useState<string | null>(null);
  const [formCreds, setFormCreds] = useState<Record<string, string>>({});
  const [formSettings, setFormSettings] = useState<Record<string, string>>({});
  const [formActive, setFormActive] = useState(true);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [savedAt, setSavedAt] = useState<string | null>(null);
  const [testing, setTesting] = useState<string | null>(null);
  const [testResult, setTestResult] = useState<Record<string, { ok: boolean; text: string }>>({});
  const [lookup, setLookup] = useState<Record<string, LookupItem[]>>({});
  const [lookupLoading, setLookupLoading] = useState<string | null>(null);
  const [lookupError, setLookupError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [cRes, iRes] = await Promise.all([
        api<{ providers: ProviderDef[] }>("/api/client/couriers/catalog"),
        api<{ configs: CourierConfig[] }>("/api/client/couriers"),
      ]);
      setProviders(cRes.providers);
      setConfigs(iRes.configs);
    } catch (e) {
      setError(friendlyError(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const configFor = (name: string) => configs.find((c) => c.provider === name);

  const openForm = (name: string) => {
    const existing = configFor(name);
    setFormCreds({});
    setFormSettings(existing?.settings ?? {});
    setFormActive(existing?.is_active ?? true);
    setFormError(null);
    setSavedAt(null);
    setLookupError(null);
    setOpenProvider(name);
  };

  const updateSetting = (key: string, value: string) => {
    setFormSettings((prev) => {
      const next = { ...prev, [key]: value };
      // When an area is picked from the datalist, fill its name too.
      if (openProvider === "redx" && key === "delivery_area_id") {
        const item = (lookup["redx-areas"] ?? []).find((i) => String(i.id) === value);
        if (item) next["delivery_area"] = item.label.split(" — ")[0];
      }
      return next;
    });
  };

  const save = async () => {
    if (!openProvider) return;
    setFormError(null);
    setSaving(true);
    try {
      await api("/api/client/couriers", {
        method: "POST",
        body: JSON.stringify({
          provider: openProvider,
          credentials: formCreds,
          settings: formSettings,
          is_active: formActive,
        }),
      });
      setSavedAt(new Date().toLocaleTimeString());
      await load();
    } catch (e) {
      setFormError(friendlyError(e));
    } finally {
      setSaving(false);
    }
  };

  const setDefault = async (name: string) => {
    const existing = configFor(name);
    if (!existing) return;
    try {
      await api("/api/client/couriers", {
        method: "POST",
        body: JSON.stringify({
          provider: name,
          credentials: {},
          is_default: true,
        }),
      });
      await load();
    } catch (e) {
      setError(friendlyError(e));
    }
  };

  const testConnection = async (name: string) => {
    setTesting(name);
    try {
      const res = await api<{ ok: boolean; detail?: string; message?: string }>(
        "/api/client/couriers/test",
        { method: "POST", body: JSON.stringify({ provider: name }) }
      );
      setTestResult((prev) => ({
        ...prev,
        [name]: { ok: res.ok, text: res.ok ? res.detail ?? "Connected." : res.message ?? "Failed." },
      }));
    } catch (e) {
      setTestResult((prev) => ({ ...prev, [name]: { ok: false, text: friendlyError(e) } }));
    } finally {
      setTesting(null);
    }
  };

  const loadLookup = async (provider: string, type: string) => {
    const listKey = `${provider}-${type.replace("_", "-")}`;
    setLookupLoading(type);
    setLookupError(null);
    try {
      const res = await api<{ items: LookupItem[] }>(
        `/api/client/couriers/${provider}/lookup?type=${type}`
      );
      setLookup((prev) => ({ ...prev, [listKey]: res.items ?? [] }));
      if (!res.items?.length) setLookupError("No items returned — check the credentials.");
    } catch (e) {
      setLookupError(friendlyError(e));
    } finally {
      setLookupLoading(null);
    }
  };

  const datalistFor = (provider: string, key: string): string | undefined => {
    if (provider === "redx" && key === "delivery_area_id") return "redx-areas";
    if (provider === "redx" && key === "pickup_store_id") return "redx-pickup-stores";
    if (provider === "pathao" && key === "store_id") return "pathao-stores";
    return undefined;
  };

  return (
    <>
      <PageHeader
        title="Couriers"
        description="Connect Steadfast, RedX or Pathao, then book shipments straight from your orders."
      />

      {error && <ErrorBanner message={error} onRetry={load} />}

      {loading ? (
        <LoadingPanel label="Loading couriers…" />
      ) : (
        <div className="grid items-start gap-4 md:grid-cols-3">
          {providers.map((p) => {
            const cfg = configFor(p.name);
            const open = openProvider === p.name;
            const result = testResult[p.name];
            return (
              <div
                key={p.name}
                className={cn(
                  "rounded-xl border bg-white p-5",
                  open && "md:col-span-3",
                  cfg?.is_default && !open ? "border-brand-300 ring-1 ring-brand-200" : "border-slate-200"
                )}
              >
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-2">
                    <Truck className="h-5 w-5 text-slate-400" aria-hidden />
                    <h3 className="text-base font-semibold text-slate-900">{p.label}</h3>
                  </div>
                  {cfg && (
                    <div className="flex gap-1.5">
                      {cfg.is_default && <Badge tone="brand">default</Badge>}
                      {!cfg.is_active && <Badge tone="neutral">off</Badge>}
                      {cfg.has_credentials && <Badge tone="success">connected</Badge>}
                    </div>
                  )}
                </div>

                {!open ? (
                  <div className="mt-4">
                    <div className="flex flex-wrap gap-2">
                      <Button size="sm" variant="secondary" onClick={() => openForm(p.name)}>
                        {cfg ? "Edit" : "Connect"}
                      </Button>
                      {cfg?.has_credentials && !cfg.is_default && (
                        <Button size="sm" variant="secondary" onClick={() => setDefault(p.name)}>
                          Set default
                        </Button>
                      )}
                      {cfg?.has_credentials && (
                        <Button
                          size="sm"
                          variant="secondary"
                          onClick={() => testConnection(p.name)}
                          disabled={testing === p.name}
                        >
                          {testing === p.name ? "Testing…" : "Test connection"}
                        </Button>
                      )}
                    </div>
                    {result && (
                      <p
                        className={cn(
                          "mt-2 text-xs",
                          result.ok ? "text-green-700" : "text-red-600"
                        )}
                        role="status"
                      >
                        {result.text}
                      </p>
                    )}
                  </div>
                ) : (
                  <div className="mt-4 grid gap-3 sm:grid-cols-2">
                    {formError && (
                      <p className="rounded-lg bg-red-50 p-2.5 text-sm text-red-700 sm:col-span-2" role="alert">
                        {formError}
                      </p>
                    )}
                    {p.credential_fields.map((f) => (
                      <Field key={f.key} label={f.label}>
                        <Input
                          type={f.type === "password" ? "password" : "text"}
                          value={formCreds[f.key] ?? ""}
                          onChange={(e) =>
                            setFormCreds((prev) => ({ ...prev, [f.key]: e.target.value }))
                          }
                          placeholder={cfg?.has_credentials ? "•••••••• (unchanged)" : ""}
                        />
                        {f.hint && <p className="mt-1 text-xs text-slate-400">{f.hint}</p>}
                      </Field>
                    ))}
                    {(p.name === "redx" || p.name === "pathao") && (
                      <div className="flex flex-wrap gap-2 sm:col-span-2">
                        {p.name === "redx" && (
                          <>
                            <Button
                              size="sm"
                              variant="secondary"
                              onClick={() => loadLookup("redx", "areas")}
                              disabled={lookupLoading === "areas"}
                            >
                              {lookupLoading === "areas" ? "Loading…" : "Load areas"}
                            </Button>
                            <Button
                              size="sm"
                              variant="secondary"
                              onClick={() => loadLookup("redx", "pickup_stores")}
                              disabled={lookupLoading === "pickup_stores"}
                            >
                              {lookupLoading === "pickup_stores" ? "Loading…" : "Load stores"}
                            </Button>
                          </>
                        )}
                        {p.name === "pathao" && (
                          <Button
                            size="sm"
                            variant="secondary"
                            onClick={() => loadLookup("pathao", "stores")}
                            disabled={lookupLoading === "stores"}
                          >
                            {lookupLoading === "stores" ? "Loading…" : "Load stores"}
                          </Button>
                        )}
                      </div>
                    )}
                    {lookupError && (
                      <p className="text-xs text-red-600 sm:col-span-2" role="alert">
                        {lookupError}
                      </p>
                    )}
                    {p.setting_fields.map((f) => {
                      const listId = datalistFor(p.name, f.key);
                      return (
                        <Field key={f.key} label={f.label}>
                          <Input
                            type={f.type === "number" ? "number" : "text"}
                            value={formSettings[f.key] ?? ""}
                            list={listId}
                            onChange={(e) => updateSetting(f.key, e.target.value)}
                            placeholder={
                              listId ? "Type to search, or load the list above" : undefined
                            }
                          />
                          {f.hint && <p className="mt-1 text-xs text-slate-400">{f.hint}</p>}
                        </Field>
                      );
                    })}
                    {["redx-areas", "redx-pickup-stores", "pathao-stores"].map((listId) =>
                      (lookup[listId]?.length ?? 0) > 0 ? (
                        <datalist key={listId} id={listId}>
                          {(lookup[listId] ?? []).map((i) => (
                            <option key={String(i.id)} value={String(i.id)}>
                              {i.label}
                            </option>
                          ))}
                        </datalist>
                      ) : null
                    )}
                    <div className="flex items-center justify-between gap-4">
                      <span className="text-sm font-medium text-slate-700">Enabled</span>
                      <Switch checked={formActive} onChange={setFormActive} label="Enabled" />
                    </div>
                    <div className="flex flex-wrap gap-2">
                      <Button size="sm" onClick={save} disabled={saving}>
                        {saving ? "Saving…" : "Save"}
                      </Button>
                      <Button
                        size="sm"
                        variant="secondary"
                        onClick={() => testConnection(p.name)}
                        disabled={testing === p.name}
                      >
                        {testing === p.name ? "Testing…" : "Test connection"}
                      </Button>
                      <Button
                        size="sm"
                        variant="secondary"
                        onClick={() => setOpenProvider(null)}
                      >
                        Close
                      </Button>
                    </div>
                    {testResult[p.name] && (
                      <p
                        className={cn(
                          "text-xs",
                          testResult[p.name].ok ? "text-green-700" : "text-red-600"
                        )}
                        role="status"
                      >
                        {testResult[p.name].text}
                      </p>
                    )}
                    {savedAt && (
                      <p className="text-xs text-green-700">Saved at {savedAt}.</p>
                    )}
                    <p className="text-xs text-slate-400">
                      Credentials are encrypted and never shown again.
                    </p>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}
    </>
  );
}
