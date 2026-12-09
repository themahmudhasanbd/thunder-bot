import type { Metadata } from "next";
import Link from "next/link";
import { ArrowLeft, ArrowRight, Languages, ShoppingBag, HandHeart, Brain, AlertTriangle } from "lucide-react";

export const metadata: Metadata = {
  title: "AI chat assistant — Thunder Bot Docs",
  description:
    "How Thunder Bot's AI sales assistant works: Bengali & English replies, product answers, COD orders, coupons, and handoff to your team.",
};

const capabilities = [
  {
    icon: Languages,
    title: "Speaks your customer's language",
    body: "The AI mirrors how the customer writes: Bangla script gets Bangla replies, Roman Bangla (“dam koto?”) gets Roman Bangla, English gets English. It understands local shorthand like “pp” (price please), “dc” (delivery charge), and “cod” — no awkward “what do you mean?” responses.",
  },
  {
    icon: ShoppingBag,
    title: "Sells from your catalog",
    body: "It searches your products, quotes exact prices, shows categories, and creates cash-on-delivery orders with the customer's name, phone, and address. It can apply your coupon codes and look up order status when a customer asks “where is my parcel?”.",
  },
  {
    icon: HandHeart,
    title: "Hands off to a human when it should",
    body: "If a customer asks for a person, or the AI isn't confident, the conversation moves to your Handoffs queue and the customer is told someone will reply shortly. You answer from Conversations — the full chat history is right there.",
  },
  {
    icon: Brain,
    title: "Remembers customers",
    body: "Durable facts (size preference, delivery area, past orders) are remembered across conversations, so repeat buyers don't repeat themselves. Sensitive data is never stored as memory.",
  },
];

const limits = [
  "It never invents products, prices, or policies — if something isn't in your catalog or FAQs, it says so and offers a human.",
  "Store orders are cash-on-delivery only; the bot doesn't take online payments from your customers.",
  "It can't browse the web or access systems outside Thunder Bot.",
  "Replies pause automatically if your workspace hits its plan's message or AI-token limit (you'll see a warning at 80%).",
];

export default function AiChat() {
  return (
    <article>
      <p className="text-xs font-semibold uppercase tracking-wider text-brand-700">Guide</p>
      <h1 className="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
        AI chat assistant
      </h1>
      <p className="mt-4 max-w-2xl text-lg text-slate-600">
        Every message to your Page is answered in under a minute — day or night — by an AI that
        knows your products, your tone, and your policies.
      </p>

      <div className="mt-10 grid gap-5 sm:grid-cols-2">
        {capabilities.map((c) => (
          <div
            key={c.title}
            className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
          >
            <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-200">
              <c.icon className="h-5 w-5" aria-hidden />
            </span>
            <h2 className="mt-4 text-base font-semibold text-slate-900">{c.title}</h2>
            <p className="mt-1.5 text-sm leading-relaxed text-slate-600">{c.body}</p>
          </div>
        ))}
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">What it can't do</h2>
      <div className="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-6">
        <ul className="space-y-3">
          {limits.map((l) => (
            <li key={l} className="flex items-start gap-2.5 text-sm leading-relaxed text-amber-900">
              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" aria-hidden />
              {l}
            </li>
          ))}
        </ul>
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Teach it over time</h2>
      <p className="mt-3 text-sm leading-relaxed text-slate-600">
        Questions the AI couldn't answer collect under <strong>Unanswered</strong>. Review them
        weekly and add the good ones to your product source's FAQ — each addition makes the bot
        smarter for every future customer. Your bot persona and FAQs can be edited anytime; changes
        apply to new conversations immediately.
      </p>

      <div className="mt-10 flex items-center justify-between border-t border-slate-200 pt-6">
        <Link
          href="/docs/getting-started"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
        >
          <ArrowLeft className="h-4 w-4" aria-hidden />
          Previous: Getting started
        </Link>
        <Link
          href="/docs/billing-payments"
          className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800"
        >
          Next: Billing &amp; payments
          <ArrowRight className="h-4 w-4" aria-hidden />
        </Link>
      </div>
    </article>
  );
}
