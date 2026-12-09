import type { Metadata } from "next";
import Link from "next/link";
import { ArrowLeft } from "lucide-react";

export const metadata: Metadata = {
  title: "MCP — Thunder Bot Docs",
  description:
    "Connect Claude, Cursor, or any MCP client to Thunder Bot's MCP server and operate your store through AI — check orders, search products, review conversations, create coupons, schedule broadcasts, and more.",
};

const quickstartSteps = [
  {
    title: "Create a personal API token",
    body: "Open your dashboard and go to Profile → API tokens. Give the token a name (e.g. “Claude”), check the mcp:read ability, and create it. The token is shown only once — copy it immediately and store it somewhere safe.",
  },
  {
    title: "Connect your AI client",
    body: "In Claude, open Settings → Connectors → Add custom connector and paste the URL https://bot.thundernexus.com/mcp. When prompted, set the Authorization header to Bearer <your token>. Cursor and other MCP clients accept the same URL + bearer token.",
  },
  {
    title: "Ask your first question",
    body: "Try “show my plan usage” — the AI will call the billing_status tool and report where you stand against your plan limits.",
  },
];

const tools = [
  { name: "search_products", desc: "Search your product catalog by name or keyword." },
  { name: "get_product", desc: "Get full details of a single product — price, stock, and description." },
  { name: "list_orders", desc: "List orders, newest first, with optional status and date filters." },
  { name: "get_order", desc: "Get the full details of one order by its code." },
  { name: "sales_analytics", desc: "Revenue, order counts, and sales trends over a chosen period." },
  { name: "list_conversations", desc: "Browse customer conversations with optional filters." },
  { name: "get_conversation", desc: "Read the full message history of one conversation." },
  { name: "billing_status", desc: "Current plan, usage versus limits, and subscription state." },
  { name: "list_invoices", desc: "List your invoices with their payment status." },
  { name: "list_coupons", desc: "List your coupons and whether each one is active." },
  { name: "thunderbot_help", desc: "Built-in help describing the tools and how to use them." },
  { name: "create_coupon", desc: "Create a discount coupon (percent or fixed). Code is auto-uppercased.", write: true },
  { name: "update_coupon", desc: "Toggle a coupon active, or change its dates, caps, and value.", write: true },
  { name: "create_broadcast", desc: "Create a SCHEDULED broadcast to a segment — never sends immediately. Requires a future scheduled_at.", write: true },
  { name: "update_product", desc: "Partially update a catalog product: price, stock, name, or category.", write: true },
  { name: "reply_to_conversation", desc: "Send a human reply into a conversation. Honors opt-out and the 24h window.", write: true },
  { name: "resolve_handoff", desc: "Hand a human-owned conversation back to the AI bot.", write: true },
  { name: "update_order_status", desc: "Move an order through pending → confirmed → preparing → shipped → delivered (or cancelled).", write: true },
  { name: "promote_faq", desc: "Promote an unanswered question into the knowledge base with your answer.", write: true },
];

const errors = [
  {
    code: "-32001",
    meaning: "Authentication failed — the token is missing, invalid, or expired.",
    fix: "Create a fresh token with the mcp:read ability and try again.",
  },
  {
    code: "-32003",
    meaning: "Forbidden — the token lacks the mcp:read ability or is an admin token.",
    fix: "Go to Profile → API tokens and make sure mcp:read is checked.",
  },
  {
    code: "-32004",
    meaning: "Not found — the product, order, conversation, invoice, or coupon doesn't exist.",
    fix: "Double-check the ID or code and try again.",
  },
  {
    code: "-32602",
    meaning: "Invalid params — a tool argument was missing or malformed.",
    fix: "Read data.errors in the response for field-level details, then fix and retry.",
  },
  {
    code: "-32029",
    meaning: "Rate limited — more than 60 calls in a minute.",
    fix: "Wait a few seconds and retry; batch large reads if this keeps happening.",
  },
];

export default function Mcp() {
  return (
    <article>
      <p className="text-xs font-semibold uppercase tracking-wider text-brand-700">Guide</p>
      <h1 className="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
        MCP (AI access)
      </h1>
      <p className="mt-4 max-w-2xl text-lg text-slate-600">
        Let Claude, Cursor, or any MCP client run your store with you — through AI.
      </p>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">What it is</h2>
      <p className="mt-4 max-w-2xl leading-relaxed text-slate-600">
        Thunder Bot exposes a <span className="font-medium text-slate-900">Model Context Protocol (MCP)</span> server at{" "}
        <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-sm text-slate-800">
          https://bot.thundernexus.com/mcp
        </code>
        . It speaks JSON-RPC 2.0 over the Streamable HTTP transport, so an AI assistant connected to it
        can look up your products, orders, conversations, and billing on your behalf — and, with
        the mcp:write scope, take actions like creating coupons or replying to customers — using only
        your workspace's data.
      </p>
      <div className="mt-6 space-y-3">
        {['"show today\u2019s orders"', '"do we sell leather backpacks?"', '"am I close to my plan limits?"'].map(
          (p) => (
            <div
              key={p}
              className="max-w-2xl rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm"
            >
              <code className="font-mono text-sm text-slate-800">{p}</code>
            </div>
          )
        )}
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Quickstart</h2>
      <ol className="mt-6 space-y-6">
        {quickstartSteps.map((s, i) => (
          <li key={s.title} className="flex gap-4">
            <span
              className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-700 text-sm font-bold text-white"
              aria-hidden
            >
              {i + 1}
            </span>
            <div>
              <h3 className="text-base font-semibold text-slate-900">{s.title}</h3>
              <p className="mt-1 max-w-2xl text-sm leading-relaxed text-slate-600">{s.body}</p>
            </div>
          </li>
        ))}
      </ol>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Tool reference</h2>
      <p className="mt-4 max-w-2xl text-sm leading-relaxed text-slate-600">
        All nineteen tools are scoped to the workspace the token belongs to — there is no workspace
        parameter. Tools marked <span className="font-medium text-slate-900">write</span> need a token
        with the mcp:write ability.
      </p>
      <div className="mt-6 overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
        <table className="w-full min-w-[560px] text-left text-sm">
          <thead>
            <tr className="border-b border-slate-200 bg-slate-50">
              <th className="px-5 py-3 font-semibold text-slate-900">Tool</th>
              <th className="px-5 py-3 font-semibold text-slate-900">What it does</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {tools.map((t) => (
              <tr key={t.name}>
                <td className="px-5 py-3">
                  <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[13px] text-slate-800">
                    {t.name}
                  </code>
                  {(t as { write?: boolean }).write && (
                    <span className="ml-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                      write
                    </span>
                  )}
                </td>
                <td className="px-5 py-3 text-slate-600">{t.desc}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Auth &amp; scopes</h2>
      <div className="mt-4 max-w-2xl space-y-4 text-sm leading-relaxed text-slate-600">
        <p>
          Every request sends <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[13px] text-slate-800">Authorization: Bearer &lt;your-token&gt;</code>.
          Tokens are personal: each one belongs to you and resolves to your workspace automatically.
        </p>
        <ul className="list-disc space-y-2 pl-5">
          <li>
            <span className="font-medium text-slate-900">mcp:read</span> — grants access to the
            read-only tools in this phase. Check it when you create the token.
          </li>
          <li>
            <span className="font-medium text-slate-900">mcp:write</span> — unlocks the eight write
            tools (coupons, broadcasts, products, order status, replies, handoffs, FAQs). Only grant
            this to an AI assistant you supervise — it can message your customers.
          </li>
        </ul>
        <p>
          Tokens can expire (set an expiry when you create one) and can be revoked at any time from
          Profile → API tokens — revoking immediately cuts the AI client's access. And one hard rule:{" "}
          <span className="font-medium text-slate-900">never paste your token into a public chat, a
          screenshot, or a shared document.</span> Treat it like a password.
        </p>
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Limits</h2>
      <ul className="mt-4 max-w-2xl list-disc space-y-2 pl-5 text-sm leading-relaxed text-slate-600">
        <li>
          <span className="font-medium text-slate-900">Rate limit:</span> 60 calls per minute per
          token. Past that, calls fail with -32029 until the window resets.
        </li>
        <li>
          <span className="font-medium text-slate-900">Write throttle:</span> write tools are limited
          to 10 calls per minute per token, on top of the 60/min overall limit.
        </li>
        <li>
          <span className="font-medium text-slate-900">Daily budget:</span> each token gets 1,000 MCP
          calls per day by default (an admin can raise or lower it per token). Past the budget, calls
          fail with -32029 until midnight. This is the runaway-agent-loop guard.
        </li>
        <li>
          <span className="font-medium text-slate-900">Broadcasts never send immediately:</span>{" "}
          create_broadcast always schedules — it requires a future scheduled_at. Double-confirm the
          audience, message, and send time with the merchant before calling it.
        </li>
        <li>
          <span className="font-medium text-slate-900">Workspace-scoped:</span> a token only ever
          sees the workspace it was created in. There's no way to reach another merchant's data.
        </li>
      </ul>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Errors</h2>
      <p className="mt-4 max-w-2xl text-sm leading-relaxed text-slate-600">
        Failures come back as JSON-RPC 2.0 error objects. Every error also carries{" "}
        <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[13px] text-slate-800">data.rest_code</code>{" "}
        with the equivalent HTTP status, and -32602 errors include field-level details in{" "}
        <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[13px] text-slate-800">data.errors</code>.
      </p>
      <div className="mt-6 overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
        <table className="w-full min-w-[640px] text-left text-sm">
          <thead>
            <tr className="border-b border-slate-200 bg-slate-50">
              <th className="px-5 py-3 font-semibold text-slate-900">Code</th>
              <th className="px-5 py-3 font-semibold text-slate-900">Meaning</th>
              <th className="px-5 py-3 font-semibold text-slate-900">What to do</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {errors.map((e) => (
              <tr key={e.code}>
                <td className="whitespace-nowrap px-5 py-3">
                  <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[13px] text-slate-800">
                    {e.code}
                  </code>
                </td>
                <td className="px-5 py-3 text-slate-600">{e.meaning}</td>
                <td className="px-5 py-3 text-slate-600">{e.fix}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="mt-10 flex items-center justify-between border-t border-slate-200 pt-6">
        <Link
          href="/docs/faq"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
        >
          <ArrowLeft className="h-4 w-4" aria-hidden />
          Previous: FAQ
        </Link>
      </div>
    </article>
  );
}
