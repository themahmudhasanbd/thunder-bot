import type { Metadata } from "next";
import Link from "next/link";
import { ArrowLeft, ArrowRight, BadgeCheck, BellRing, FileText, ReceiptText, Wallet } from "lucide-react";

export const metadata: Metadata = {
  title: "Billing & payments — Thunder Bot Docs",
  description:
    "Thunder Bot plans and limits, how to pay online via Uddokta Pay or manually with bKash/Nagad/Rocket, invoices, receipts, and cancellations.",
};

const plans = [
  {
    name: "Free",
    price: "৳0",
    period: "forever",
    limits: ["100 messages / month", "30 conversations / month", "50K AI tokens / month", "20 products", "1 Facebook Page"],
    note: "Try the bot on your Page before committing.",
  },
  {
    name: "Basic",
    price: "৳499",
    period: "/ month",
    limits: ["2,000 messages / month", "500 conversations / month", "1M AI tokens / month", "200 products", "3 Facebook Pages"],
    note: "For growing stores with steady Messenger traffic.",
    highlight: true,
  },
  {
    name: "Pro",
    price: "৳1,499",
    period: "/ month",
    limits: ["10,000 messages / month", "2,000 conversations / month", "5M AI tokens / month", "1,000 products", "10 Facebook Pages"],
    note: "For high-volume sellers and agencies.",
  },
];

const paySteps = [
  {
    icon: Wallet,
    title: "Option 1 — Pay online",
    body: "If online payment is enabled, open Billing → Invoices and click “Pay online” on any unpaid invoice. You'll be taken to a secure checkout where you can pay with bKash, Nagad, Rocket, Upay, bank transfer, or card. Your invoice is marked paid and your subscription activates automatically once the payment is confirmed.",
  },
  {
    icon: BadgeCheck,
    title: "Option 2 — Pay manually, then “I've paid”",
    body: "Send the invoice amount to the bKash / Nagad / Rocket number shown on your Billing page. Then click “I've paid”, enter the transaction ID (TrxID) from your payment SMS, and submit. Our team verifies it — usually within a few hours — and your receipt is issued automatically. Each TrxID can only be used once.",
  },
];

export default function BillingPayments() {
  return (
    <article>
      <p className="text-xs font-semibold uppercase tracking-wider text-brand-700">Guide</p>
      <h1 className="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
        Billing &amp; payments
      </h1>
      <p className="mt-4 max-w-2xl text-lg text-slate-600">
        Simple monthly plans, two ways to pay, and a paper trail for every taka.
      </p>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Plans</h2>
      <div className="mt-5 grid gap-5 lg:grid-cols-3">
        {plans.map((p) => (
          <div
            key={p.name}
            className={
              p.highlight
                ? "rounded-2xl border-2 border-brand-700 bg-white p-6 shadow-md"
                : "rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
            }
          >
            <h3 className="text-base font-semibold text-slate-900">{p.name}</h3>
            <p className="mt-2">
              <span className="text-3xl font-bold text-slate-900">{p.price}</span>
              <span className="text-sm text-slate-500">{p.period}</span>
            </p>
            <ul className="mt-4 space-y-2">
              {p.limits.map((l) => (
                <li key={l} className="flex items-start gap-2 text-sm text-slate-600">
                  <BadgeCheck className="mt-0.5 h-4 w-4 shrink-0 text-brand-700" aria-hidden />
                  {l}
                </li>
              ))}
            </ul>
            <p className="mt-4 border-t border-slate-100 pt-3 text-xs leading-relaxed text-slate-500">
              {p.note}
            </p>
          </div>
        ))}
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">How to pay your invoice</h2>
      <p className="mt-3 max-w-2xl text-sm leading-relaxed text-slate-600">
        When a plan is assigned to your workspace, an invoice is issued (numbered like{" "}
        <code className="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-mono">INV-2026-0001</code>).
        Pay it either way:
      </p>
      <div className="mt-5 grid gap-5 sm:grid-cols-2">
        {paySteps.map((s) => (
          <div key={s.title} className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-200">
              <s.icon className="h-5 w-5" aria-hidden />
            </span>
            <h3 className="mt-4 text-base font-semibold text-slate-900">{s.title}</h3>
            <p className="mt-1.5 text-sm leading-relaxed text-slate-600">{s.body}</p>
          </div>
        ))}
      </div>

      <h2 className="mt-12 text-xl font-semibold text-slate-900">Invoices &amp; receipts</h2>
      <div className="mt-4 grid gap-5 sm:grid-cols-2">
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <FileText className="h-5 w-5 text-brand-700" aria-hidden />
          <h3 className="mt-3 text-base font-semibold text-slate-900">Invoices</h3>
          <p className="mt-1.5 text-sm leading-relaxed text-slate-600">
            Every billing period gets a sequential invoice with the plan, period, amount, and due
            date. Find them under Billing → Invoices, with filters by status and workspace.
          </p>
        </div>
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <ReceiptText className="h-5 w-5 text-brand-700" aria-hidden />
          <h3 className="mt-3 text-base font-semibold text-slate-900">Receipts</h3>
          <p className="mt-1.5 text-sm leading-relaxed text-slate-600">
            Once payment is verified, a receipt (numbered like{" "}
            <code className="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-mono">REC-2026-0001</code>)
            is issued automatically and stored under Billing → Receipts for your records.
          </p>
        </div>
      </div>

      <h2 className="mt-12 flex items-center gap-2 text-xl font-semibold text-slate-900">
        <BellRing className="h-5 w-5 text-brand-700" aria-hidden />
        Limits, warnings &amp; reminders
      </h2>
      <ul className="mt-4 space-y-3 text-sm leading-relaxed text-slate-600">
        <li>
          <strong className="text-slate-900">80% warning.</strong> When any usage meter (messages,
          conversations, AI tokens) crosses 80% of your plan, your Billing page shows an amber
          warning so you can upgrade before anything stops.
        </li>
        <li>
          <strong className="text-slate-900">At the limit.</strong> AI replies pause and new
          products/pages are blocked until you upgrade or the next billing cycle starts. Your data
          is never deleted.
        </li>
        <li>
          <strong className="text-slate-900">Overdue invoices.</strong> You'll get email reminders
          7, 14, and 30 days after the due date. Unpaid subscriptions are marked past-due after 30
          days and expire after 45.
        </li>
        <li>
          <strong className="text-slate-900">Cancellation.</strong> Cancel anytime — immediately, or
          at the end of your current billing period (you keep access until then). See our{" "}
          <Link href="/refund" className="font-medium text-brand-700 hover:underline">
            Refund Policy
          </Link>{" "}
          for details.
        </li>
      </ul>

      <div className="mt-10 flex items-center justify-between border-t border-slate-200 pt-6">
        <Link
          href="/docs/ai-chat"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
        >
          <ArrowLeft className="h-4 w-4" aria-hidden />
          Previous: AI chat assistant
        </Link>
        <Link
          href="/docs/faq"
          className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800"
        >
          Next: FAQ
          <ArrowRight className="h-4 w-4" aria-hidden />
        </Link>
      </div>
    </article>
  );
}
