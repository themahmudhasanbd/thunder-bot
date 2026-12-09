import type { Metadata } from "next";
import Link from "next/link";
import { ArrowLeft, ArrowRight, CheckCircle2 } from "lucide-react";

export const metadata: Metadata = {
  title: "Getting started — Thunder Bot Docs",
  description:
    "Set up Thunder Bot in five steps: sign in, connect your Facebook Page, add products, customize the bot, and test before going live.",
};

const steps = [
  {
    title: "Sign in to your dashboard",
    body: "Open bot.thundernexus.com/login and sign in with the account created for your business. Everything you manage — pages, products, orders, billing — lives in this one dashboard.",
  },
  {
    title: "Connect your Facebook Page",
    body: "Go to Pages and click Connect. You'll be taken to Facebook to authorize Thunder Bot (it needs permission to read and reply to your Page's messages). Pick the Page, confirm, and you're connected — webhooks and a default Get Started button with ice-breakers are set up automatically. You must be an admin of the Page to connect it.",
  },
  {
    title: "Add your products",
    body: "Go to Product source and build your catalog: product names, prices, and short descriptions. Set your bot persona (how it should talk — friendly, formal, playful) and add FAQs so the AI answers common questions (delivery charge, return policy, opening hours) in your own words.",
  },
  {
    title: "Customize the Messenger profile",
    body: "From Pages → your page's profile settings, edit the ice-breaker questions customers see when they first open chat, and the persistent menu shortcuts. Keep them short — they appear as tappable chips.",
  },
  {
    title: "Test in the playground, then go live",
    body: "Open the Playground and chat with your bot exactly like a customer would: ask for prices, try short forms like “pp” or “dam koto”, place a test order. When the answers look right, make sure the bot is enabled on your Page — every new Messenger conversation from then on gets an instant AI reply.",
  },
];

const checklist = [
  "Bot replies in the same language the customer uses",
  "Prices shown match your catalog exactly",
  "Test order appears under Orders with correct totals",
  "Unanswered questions show up under Unanswered so you can add them to your FAQs",
];

export default function GettingStarted() {
  return (
    <article>
      <p className="text-xs font-semibold uppercase tracking-wider text-brand-700">Guide</p>
      <h1 className="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
        Getting started
      </h1>
      <p className="mt-4 max-w-2xl text-lg text-slate-600">
        Five steps from zero to a live AI sales assistant on your Facebook Page. Most merchants
        finish in under 30 minutes.
      </p>

      <ol className="mt-10 space-y-5">
        {steps.map((s, i) => (
          <li
            key={s.title}
            className="flex gap-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
          >
            <span
              className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-700 text-sm font-bold text-white"
              aria-hidden
            >
              {i + 1}
            </span>
            <div>
              <h2 className="text-lg font-semibold text-slate-900">{s.title}</h2>
              <p className="mt-1.5 text-sm leading-relaxed text-slate-600">{s.body}</p>
            </div>
          </li>
        ))}
      </ol>

      <div className="mt-10 rounded-2xl border border-emerald-200 bg-emerald-50 p-6">
        <h2 className="text-base font-semibold text-emerald-900">Before you switch it on</h2>
        <ul className="mt-3 space-y-2.5">
          {checklist.map((c) => (
            <li key={c} className="flex items-start gap-2.5 text-sm text-emerald-900">
              <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" aria-hidden />
              {c}
            </li>
          ))}
        </ul>
      </div>

      <div className="mt-10 flex items-center justify-between border-t border-slate-200 pt-6">
        <Link
          href="/docs"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
        >
          <ArrowLeft className="h-4 w-4" aria-hidden />
          All guides
        </Link>
        <Link
          href="/docs/ai-chat"
          className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800"
        >
          Next: AI chat assistant
          <ArrowRight className="h-4 w-4" aria-hidden />
        </Link>
      </div>
    </article>
  );
}
