// Thunder Bot dashboard — domain types & helpers for the extended API
// contract (pages, orders, handoffs, analytics, playground, settings,
// users, queue, unanswered, onboarding). The sibling Laravel backend is
// being built in parallel, so every shape is tolerant of missing fields.

import { unwrap } from "./api";

/**
 * Accept every list envelope the API might use: a bare array,
 * { data: [...] } (Laravel paginator), or a named key like { pages: [...] }.
 */
export function unwrapKey<T>(res: unknown, keys: string[]): T[] {
  if (Array.isArray(res)) return res as T[];
  if (res && typeof res === "object") {
    const o = res as Record<string, unknown>;
    for (const k of keys) {
      if (Array.isArray(o[k])) return o[k] as T[];
    }
  }
  return unwrap<T>(res);
}

/** Laravel paginator meta — every field optional so the UI degrades gracefully. */
export interface PageMeta {
  current_page?: number;
  last_page?: number;
  per_page?: number;
  total?: number;
}

/** Pull { meta } out of a paginated index response, tolerant of missing shapes. */
export function metaOf(res: unknown): PageMeta | null {
  if (res && typeof res === "object") {
    const m = (res as Record<string, unknown>).meta;
    if (m && typeof m === "object") return m as PageMeta;
  }
  return null;
}

/* ------------------------------------------------------------------ */
/* Pages (client Facebook page connections)                             */
/* ------------------------------------------------------------------ */

export interface PageConnection {
  id: number;
  page_id?: string;
  name?: string;
  bot_enabled?: boolean;
  webhook_subscribed?: boolean;
  connected_at?: string;
  [key: string]: unknown;
}

export function pageDisplayName(p: PageConnection): string {
  const n = p.name;
  return typeof n === "string" && n.trim() ? n : `Page ${p.page_id ?? p.id}`;
}

export interface MenuEntry {
  title: string;
  payload: string;
}

export interface IceBreakerEntry {
  question: string;
  payload: string;
}

export interface MessengerProfile {
  ice_breakers?: IceBreakerEntry[];
  get_started?: string;
  persistent_menu?: MenuEntry[];
  [key: string]: unknown;
}

export function normalizeProfile(res: unknown): MessengerProfile {
  const o =
    (res as { profile?: MessengerProfile } | null)?.profile ??
    (res as MessengerProfile | null) ??
    {};
  const menu = Array.isArray(o.persistent_menu) ? o.persistent_menu : [];
  const breakers = Array.isArray(o.ice_breakers) ? o.ice_breakers : [];
  return {
    ice_breakers: breakers
      .filter((b) => b && typeof b === "object")
      .map((b) => {
        const e = b as unknown as Record<string, unknown>;
        return {
          question: String(e.question ?? ""),
          payload: String(e.payload ?? ""),
        };
      }),
    get_started: typeof o.get_started === "string" ? o.get_started : "",
    persistent_menu: menu
      .filter((m) => m && typeof m === "object")
      .map((m) => {
        const e = m as unknown as Record<string, unknown>;
        return {
          title: String(e.title ?? ""),
          payload: String(e.payload ?? ""),
        };
      }),
  };
}

/* ------------------------------------------------------------------ */
/* Catalog (ManualCatalogAdapter: config.catalog)                       */
/* ------------------------------------------------------------------ */

export interface CatalogProduct {
  id: string;
  name: string;
  price: number;
  original_price?: number;
  currency?: string;
  description?: string;
  category?: string;
  brand?: string;
  image_url?: string;
  stock?: number;
}

export function normalizeCatalog(value: unknown): CatalogProduct[] {
  if (!Array.isArray(value)) return [];
  return value
    .filter((v) => v && typeof v === "object")
    .map((v, i) => {
      const o = v as Record<string, unknown>;
      const price = Number(o.price);
      return {
        id: String(o.id ?? `p-${Date.now()}-${i}`),
        name: String(o.name ?? ""),
        price: Number.isFinite(price) ? price : 0,
        original_price: o.original_price === undefined || o.original_price === null || o.original_price === "" ? undefined : Number(o.original_price),
        currency: typeof o.currency === "string" && o.currency ? o.currency : undefined,
        description: typeof o.description === "string" ? o.description : undefined,
        category: typeof o.category === "string" ? o.category : undefined,
        brand: typeof o.brand === "string" ? o.brand : undefined,
        image_url: typeof o.image_url === "string" ? o.image_url : undefined,
        stock: o.stock === undefined || o.stock === null || o.stock === "" ? undefined : Number(o.stock),
      } as CatalogProduct;
    });
}

/** Format a price in taka, e.g. ৳1,250 */
export function formatTaka(value: unknown): string {
  const n = typeof value === "number" ? value : Number(value);
  if (!Number.isFinite(n)) return "—";
  return `৳${n.toLocaleString("en-US")}`;
}

/* ------------------------------------------------------------------ */
/* Orders                                                              */
/* ------------------------------------------------------------------ */

export interface OrderItem {
  name?: string;
  product_name?: string;
  quantity?: number;
  qty?: number;
  price?: number;
  [key: string]: unknown;
}

export interface Order {
  id: number;
  order_number?: string;
  customer_name?: string;
  customer_phone?: string;
  customer_address?: string;
  shipping_address?: string;
  address?: string;
  items?: OrderItem[];
  total?: number;
  currency?: string;
  status?: string;
  created_at?: string;
  workspace_name?: string;
  [key: string]: unknown;
}

export const ORDER_STATUSES = [
  "pending",
  "confirmed",
  "preparing",
  "shipped",
  "delivered",
  "cancelled",
] as const;

export function orderItemCount(o: Order): number {
  if (!Array.isArray(o.items)) return 0;
  return o.items.reduce((sum, it) => sum + (Number(it.quantity ?? it.qty ?? 1) || 1), 0);
}

export function orderAddress(o: Order): string {
  const a = o.shipping_address ?? o.customer_address ?? o.address;
  return typeof a === "string" && a.trim() ? a : "—";
}

export function orderItemName(it: OrderItem): string {
  const n = it.name ?? it.product_name;
  return typeof n === "string" && n.trim() ? n : "Item";
}

export function orderTone(status?: string): "neutral" | "brand" | "success" | "warning" | "danger" | "info" {
  switch ((status ?? "").toLowerCase()) {
    case "delivered":
      return "success";
    case "cancelled":
      return "danger";
    case "pending":
      return "warning";
    case "confirmed":
      return "info";
    case "preparing":
      return "brand";
    case "shipped":
      return "info";
    default:
      return "neutral";
  }
}

/* ------------------------------------------------------------------ */
/* Handoffs (client)                                                   */
/* ------------------------------------------------------------------ */

export interface ClientHandoff {
  id: number;
  conversation_id?: number;
  psid?: string;
  customer_name?: string;
  page_name?: string;
  status?: string;
  handoff_notes?: string;
  notes?: string;
  last_message_at?: string;
  message_count?: number;
  created_at?: string;
  [key: string]: unknown;
}

export function handoffNotes(h: ClientHandoff): string {
  const n = h.handoff_notes ?? h.notes;
  return typeof n === "string" ? n : "";
}

/** "3h ago", "2d ago", "just now" */
export function relativeTime(iso?: string): string {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "—";
  const secs = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
  if (secs < 60) return "just now";
  const mins = Math.floor(secs / 60);
  if (mins < 60) return `${mins}m ago`;
  const hours = Math.floor(mins / 60);
  if (hours < 24) return `${hours}h ago`;
  const days = Math.floor(hours / 24);
  if (days < 30) return `${days}d ago`;
  const months = Math.floor(days / 30);
  return `${months}mo ago`;
}

/* ------------------------------------------------------------------ */
/* Analytics                                                           */
/* ------------------------------------------------------------------ */

export interface AnalyticsDay {
  date: string;
  inbound: number;
  outbound: number;
}

export interface AnalyticsTotals {
  conversations: number;
  messages_in: number;
  messages_out: number;
  handoffs: number;
  handoff_rate: number;
  orders: number;
  orders_total: number;
}

export interface AnalyticsFunnel {
  started: number;
  engaged: number;
  ordered: number;
  no_reply: number;
  reply_rate: number;
  conversion_rate: number;
}

export interface AnalyticsAttribution {
  attributed_orders: number;
  attributed_revenue: number;
  unattributed_orders: number;
  avg_order_value: number;
}

export interface AnalyticsAiVsHuman {
  ai_only_conversations: number;
  human_touched_conversations: number;
  ai_orders: number;
  ai_revenue: number;
  human_orders: number;
  human_revenue: number;
}

export interface AnalyticsOrderDay {
  date: string;
  orders: number;
  revenue: number;
}

export interface AnalyticsData {
  range_days: number;
  messages_per_day: AnalyticsDay[];
  orders_per_day: AnalyticsOrderDay[];
  totals: AnalyticsTotals;
  funnel: AnalyticsFunnel;
  attribution: AnalyticsAttribution;
  ai_vs_human: AnalyticsAiVsHuman;
  median_first_response_seconds?: number | null;
}

function num(v: unknown): number {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
}

export function normalizeAnalytics(res: unknown): AnalyticsData | null {
  if (!res || typeof res !== "object") return null;
  const o = res as Record<string, unknown>;
  const days = Array.isArray(o.messages_per_day)
    ? (o.messages_per_day as Record<string, unknown>[]).map((d) => ({
        date: String(d.date ?? ""),
        inbound: num(d.inbound),
        outbound: num(d.outbound),
      }))
    : [];
  const t = (o.totals ?? {}) as Record<string, unknown>;
  const f = (o.funnel ?? {}) as Record<string, unknown>;
  const at = (o.attribution ?? {}) as Record<string, unknown>;
  const ah = (o.ai_vs_human ?? {}) as Record<string, unknown>;
  const odays = Array.isArray(o.orders_per_day)
    ? (o.orders_per_day as Record<string, unknown>[]).map((d) => ({
        date: String(d.date ?? ""),
        orders: num(d.orders),
        revenue: num(d.revenue),
      }))
    : [];
  return {
    range_days: num(o.range_days) || days.length || 30,
    messages_per_day: days,
    orders_per_day: odays,
    totals: {
      conversations: num(t.conversations),
      messages_in: num(t.messages_in),
      messages_out: num(t.messages_out),
      handoffs: num(t.handoffs),
      handoff_rate: num(t.handoff_rate),
      orders: num(t.orders),
      orders_total: num(t.orders_total),
    },
    funnel: {
      started: num(f.started),
      engaged: num(f.engaged),
      ordered: num(f.ordered),
      no_reply: num(f.no_reply),
      reply_rate: num(f.reply_rate),
      conversion_rate: num(f.conversion_rate),
    },
    attribution: {
      attributed_orders: num(at.attributed_orders),
      attributed_revenue: num(at.attributed_revenue),
      unattributed_orders: num(at.unattributed_orders),
      avg_order_value: num(at.avg_order_value),
    },
    ai_vs_human: {
      ai_only_conversations: num(ah.ai_only_conversations),
      human_touched_conversations: num(ah.human_touched_conversations),
      ai_orders: num(ah.ai_orders),
      ai_revenue: num(ah.ai_revenue),
      human_orders: num(ah.human_orders),
      human_revenue: num(ah.human_revenue),
    },
    median_first_response_seconds:
      o.median_first_response_seconds === null || o.median_first_response_seconds === undefined
        ? null
        : num(o.median_first_response_seconds),
  };
}

export function formatDuration(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined || !Number.isFinite(seconds)) return "—";
  if (seconds < 60) return `${Math.round(seconds)}s`;
  const m = Math.floor(seconds / 60);
  if (m < 60) return `${m}m ${Math.round(seconds % 60)}s`;
  const h = Math.floor(m / 60);
  return `${h}h ${m % 60}m`;
}

/* ------------------------------------------------------------------ */
/* Playground                                                          */
/* ------------------------------------------------------------------ */

export interface PlaygroundResult {
  reply: string;
  tools_used: string[];
}

export function normalizePlayground(res: unknown): PlaygroundResult {
  const o = (res ?? {}) as Record<string, unknown>;
  const tools = Array.isArray(o.tools_used)
    ? o.tools_used.map((t) => String(t)).filter(Boolean)
    : [];
  const reply = o.reply ?? o.message ?? o.text;
  return { reply: typeof reply === "string" ? reply : "", tools_used: tools };
}

/* ------------------------------------------------------------------ */
/* Unanswered questions                                                */
/* ------------------------------------------------------------------ */

export interface UnansweredItem {
  id: number;
  question: string;
  conversation_id?: number;
  created_at?: string;
  resolved?: boolean;
  [key: string]: unknown;
}

/* ------------------------------------------------------------------ */
/* Onboarding                                                          */
/* ------------------------------------------------------------------ */

export interface OnboardingStep {
  key: string;
  label: string;
  done: boolean;
}

/** Map a backend step key to the dashboard page that completes it. */
export function stepHref(key: string): string {
  const k = key.toLowerCase();
  if (k.includes("page") || k.includes("facebook") || k.includes("connect")) return "/client/pages";
  if (k.includes("catalog") || k.includes("product")) return "/client/product-source";
  if (k.includes("persona") || k.includes("faq") || k.includes("knowledge")) return "/client/product-source";
  if (k.includes("playground") || k.includes("test") || k.includes("try")) return "/client/playground";
  if (k.includes("order")) return "/client/orders";
  if (k.includes("handover") || k.includes("handoff")) return "/client/handoffs";
  return "/client/pages";
}

/* ------------------------------------------------------------------ */
/* Settings (client)                                                   */
/* ------------------------------------------------------------------ */

export interface ClientSettings {
  business_name?: string;
  handoff_notification_email?: string;
  [key: string]: unknown;
}

/* ------------------------------------------------------------------ */
/* Admin: users & queue                                                */
/* ------------------------------------------------------------------ */

export interface AdminUser {
  id: number;
  name: string;
  email: string;
  role: "admin" | "client";
  workspace_id?: number | string | null;
  workspace_name?: string;
  is_active?: boolean;
  created_at?: string;
  [key: string]: unknown;
}

export interface FailedJob {
  id: number | string;
  queue?: string;
  payload_excerpt?: string;
  payload?: string;
  exception_excerpt?: string;
  exception?: string;
  failed_at?: string;
  [key: string]: unknown;
}

export function failedJobExcerpt(j: FailedJob): { payload: string; exception: string } {
  const payload = j.payload_excerpt ?? j.payload;
  const exception = j.exception_excerpt ?? j.exception;
  return {
    payload: typeof payload === "string" ? payload : "—",
    exception: typeof exception === "string" ? exception : "—",
  };
}
