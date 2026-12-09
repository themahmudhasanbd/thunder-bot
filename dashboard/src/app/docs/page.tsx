import type { Metadata } from "next";
import Link from "next/link";
import {
  ArrowRight,
  BookOpen,
  CreditCard,
  HelpCircle,
  MessagesSquare,
  Rocket,
  ShieldCheck,
  Terminal,
} from "lucide-react";

export const metadata: Metadata = {
  title: "Documentation — Thunder Bot",
  description:
    "Guides for Thunder Bot: getting started, the AI chat assistant, billing & payments, and frequently asked questions.",
};

const guides = [
  {
    href: "/docs/getting-started",
    icon: Rocket,
    title: "Getting started",
    body: "Connect your Facebook Page, add your products, and go live in five steps.",
    time: "5 min",
  },
  {
    href: "/docs/ai-chat",
    icon: MessagesSquare,
    title: "AI chat assistant",
    body: "How the AI replies in Bangla & English, takes COD orders, and hands off to your team.",
    time: "4 min",
  },
  {
    href: "/docs/billing-payments",
    icon: CreditCard,
    title: "Billing & payments",
    body: "Plans and limits, paying online or via bKash/Nagad/Rocket, invoices and receipts.",
    time: "6 min",
  },
  {
    href: "/docs/mcp",
    icon: Terminal,
    title: "MCP (AI access)",
    body: "Let your own AI assistants use Thunder Bot through the Model Context Protocol.",
    time: "8 min",
  },
  {
    href: "/docs/faq",
    icon: HelpCircle,
    title: "FAQ",
    body: "Answers to the questions every new merchant asks before switching on the bot.",
    time: "3 min",
  },
];

const policies = [
  { href: "/terms", icon: BookOpen, label: "Terms of Service" },
  { href: "/privacy", icon: ShieldCheck, label: "Privacy Policy" },
  { href: "/refund", icon: CreditCard, label: "Refund Policy" },
];

export default function DocsIndex() {
  return (
    <div>
      <div className="relative overflow-hidden rounded-3xl border border-slate-200 bg-gradient-to-b from-brand-50/70 to-white px-6 py-10 sm:px-10">
        <div aria-hidden className="dot-grid absolute inset-0 opacity-50 [mask-image:radial-gradient(ellipse_60%_80%_at_80%_20%,black,transparent)]" />
        <div className="relative">
          <p className="text-xs font-semibold uppercase tracking-[0.14em] text-brand-700">Documentation</p>
          <h1 className="mt-2 max-w-lg text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
            Thunder Bot docs
          </h1>
          <p className="mt-3 max-w-2xl leading-relaxed text-slate-600">
            Thunder Bot is an AI sales assistant for your Facebook Page: it answers customers in
            Bengali or English, recommends products from your catalog, and takes cash-on-delivery
            orders while you sleep. These guides cover everything from setup to billing.
          </p>
        </div>
      </div>

      <div className="mt-8 grid gap-4 sm:grid-cols-2">
        {guides.map((g) => (
          <Link
            key={g.href}
            href={g.href}
            className="group rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition-all hover:-translate-y-0.5 hover:border-brand-200 hover:shadow-lg hover:shadow-brand-900/5"
          >
            <div className="flex items-start justify-between">
              <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-100 transition-colors group-hover:bg-brand-700 group-hover:text-white">
                <g.icon className="h-5 w-5" aria-hidden />
              </span>
              <span className="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-medium text-slate-500">
                {g.time}
              </span>
            </div>
            <h2 className="mt-4 text-lg font-semibold tracking-tight text-slate-900">{g.title}</h2>
            <p className="mt-1.5 text-sm leading-relaxed text-slate-600">{g.body}</p>
            <span className="mt-4 inline-flex items-center gap-1.5 text-sm font-medium text-brand-700">
              Read guide
              <ArrowRight className="h-4 w-4 transition-transform group-hover:translate-x-0.5" aria-hidden />
            </span>
          </Link>
        ))}
      </div>

      <div className="mt-8 rounded-2xl border border-slate-200 bg-slate-50/70 p-6 sm:p-7">
        <h2 className="text-base font-semibold tracking-tight text-slate-900">Policies</h2>
        <p className="mt-1 text-sm text-slate-600">The fine print, written plainly.</p>
        <div className="mt-4 flex flex-wrap gap-3">
          {policies.map((p) => (
            <Link
              key={p.href}
              href={p.href}
              className="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-700 ring-1 ring-inset ring-slate-300 transition-colors hover:bg-slate-50 hover:text-brand-700"
            >
              <p.icon className="h-4 w-4 text-slate-500" aria-hidden />
              {p.label}
            </Link>
          ))}
        </div>
      </div>

      <div className="relative mt-8 overflow-hidden rounded-2xl bg-brand-950 p-6 text-white sm:p-8">
        <div aria-hidden className="auth-panel-texture absolute inset-0 opacity-40" />
        <div className="relative">
          <h2 className="text-lg font-semibold tracking-tight">Still stuck?</h2>
          <p className="mt-1.5 max-w-xl text-sm leading-relaxed text-brand-200">
            Every client dashboard has a built-in AI support assistant (bottom-right corner) that
            knows your workspace and can walk you through any setting.
          </p>
          <Link
            href="/login"
            className="mt-4 inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-brand-900 transition-colors hover:bg-brand-50"
          >
            Open your dashboard
            <ArrowRight className="h-4 w-4" aria-hidden />
          </Link>
        </div>
      </div>
    </div>
  );
}
