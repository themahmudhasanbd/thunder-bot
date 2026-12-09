// Thunder Bot API client.
// All endpoints are same-origin by default: NEXT_PUBLIC_API_BASE is an
// optional override (defaults to "" so calls go to /api/* on this origin).
// The Laravel backend is being built in parallel and may not exist yet —
// callers must treat every fetch as fallible and render empty/error states.

export const API_BASE: string = process.env.NEXT_PUBLIC_API_BASE ?? "";

export class ApiError extends Error {
  status: number;
  constructor(status: number, message: string) {
    super(message);
    this.name = "ApiError";
    this.status = status;
  }
}

function safeJson(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return {};
  }
}

export async function api<T>(path: string, options: RequestInit = {}): Promise<T> {
  let token: string | null = null;
  try {
    token = window.localStorage.getItem("tb_token");
  } catch {
    token = null;
  }

  const headers: Record<string, string> = {
    "Content-Type": "application/json",
    Accept: "application/json",
  };
  if (token) headers["Authorization"] = `Bearer ${token}`;

  let res: Response;
  try {
    res = await fetch(`${API_BASE}${path}`, {
      ...options,
      headers: { ...headers, ...((options.headers as Record<string, string> | undefined) ?? {}) },
    });
  } catch {
    throw new ApiError(0, "Could not reach the Thunder Bot API. The backend may not be up yet — try again in a moment.");
  }

  if (res.status === 401) {
    try {
      window.localStorage.removeItem("tb_token");
      window.localStorage.removeItem("tb_user");
    } catch {
      /* noop */
    }
    if (typeof window !== "undefined" && window.location.pathname !== "/login") {
      window.location.href = "/login";
    }
    throw new ApiError(401, "Your session has expired. Please sign in again.");
  }

  const text = await res.text();
  const data = safeJson(text);

  if (!res.ok) {
    const msg =
      data && typeof data === "object"
        ? ((data as Record<string, unknown>).message ?? (data as Record<string, unknown>).error)
        : null;
    throw new ApiError(res.status, typeof msg === "string" && msg ? msg : `Request failed (HTTP ${res.status}).`);
  }

  return data as T;
}

/**
 * Laravel-style list responses may arrive as a bare array or as
 * { data: [...] }. Accept either; return [] for anything else.
 */
export function unwrap<T>(res: unknown): T[] {
  if (Array.isArray(res)) return res as T[];
  if (res && typeof res === "object") {
    const d = (res as Record<string, unknown>).data;
    if (Array.isArray(d)) return d as T[];
  }
  return [];
}

export function friendlyError(e: unknown): string {
  if (e instanceof ApiError) return e.message;
  if (e instanceof Error) return e.message;
  return "Something went wrong. Please try again.";
}

/* ------------------------------------------------------------------ */
/* Domain types (shaped to the API contract; extra fields tolerated)    */
/* ------------------------------------------------------------------ */

export interface User {
  id: number;
  name: string;
  email: string;
  role: "admin" | "client";
  workspace_id: number | null;
  two_factor_enabled?: boolean;
}

export interface Workspace {
  id: number;
  name: string;
  slug?: string;
  created_at?: string;
  pages_count?: number;
  conversations_count?: number;
  [key: string]: unknown;
}

export interface FbPage {
  id: number;
  workspace_id?: number;
  page_id?: string;
  page_name?: string;
  name?: string;
  status?: string;
  created_at?: string;
  [key: string]: unknown;
}

export interface Adapter {
  type: string;
  label: string;
  description?: string;
  [key: string]: unknown;
}

export interface ProductSource {
  id: number;
  workspace_id?: number;
  type: string;
  name: string;
  config?: Record<string, unknown> | null;
  bot_persona?: string | null;
  knowledge_base?: unknown;
  created_at?: string;
  [key: string]: unknown;
}

export interface WorkspaceDetail {
  workspace: Workspace;
  pages: FbPage[];
  product_sources: ProductSource[];
}

export interface Conversation {
  id: number;
  workspace_id?: number;
  workspace_name?: string;
  customer_name?: string;
  customer_psid?: string;
  status?: string;
  last_message_at?: string;
  created_at?: string;
  messages_count?: number;
  [key: string]: unknown;
}

export interface ChatMessage {
  id: number;
  role?: string;
  sender?: string;
  sender_type?: string;
  body?: string;
  text?: string;
  message?: string;
  created_at?: string;
  [key: string]: unknown;
}

export interface ConversationDetail {
  conversation: Conversation;
  messages: ChatMessage[];
}

export interface Handoff {
  id: number;
  workspace_id?: number;
  workspace_name?: string;
  conversation_id?: number;
  customer_name?: string;
  reason?: string;
  notes?: string;
  status?: string;
  created_at?: string;
  [key: string]: unknown;
}

export interface ClientOverview {
  conversations_count: number;
  messages_count: number;
  handoffs_count: number;
  product_source?: { name?: string; type?: string } | null;
  [key: string]: unknown;
}

/* ------------------------------------------------------------------ */
/* Small helpers                                                       */
/* ------------------------------------------------------------------ */

export function messageText(m: ChatMessage): string {
  const v = m.body ?? m.text ?? m.message;
  return typeof v === "string" ? v : "";
}

export function messageSender(m: ChatMessage): "customer" | "bot" | "agent" {
  const raw = String(m.role ?? m.sender ?? m.sender_type ?? "customer").toLowerCase();
  if (raw.includes("bot") || raw.includes("assistant") || raw.includes("ai")) return "bot";
  if (raw.includes("agent") || raw.includes("human") || raw.includes("admin")) return "agent";
  return "customer";
}

export function displayName(v: unknown, fallback = "—"): string {
  return typeof v === "string" && v.trim() ? v : fallback;
}

export function formatDateTime(iso?: string): string {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "—";
  return d.toLocaleString("en-GB", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}
