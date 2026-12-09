import type { Metadata } from "next";
import Link from "next/link";
import { ArrowLeft } from "lucide-react";

export const metadata: Metadata = {
  title: "FAQ — Thunder Bot Docs",
  description:
    "Frequently asked questions about Thunder Bot: pricing, languages, Facebook requirements, data, limits, and cancellation.",
};

const faqs = [
  {
    q: "What exactly is Thunder Bot?",
    a: "Thunder Bot is an AI sales assistant that lives in your Facebook Page's Messenger. It replies to customers instantly — in Bengali or English — answers product questions, and creates cash-on-delivery orders. You manage everything (pages, products, orders, billing) from one web dashboard.",
  },
  {
    q: "What do I need on Facebook's side?",
    a: "You need to be an admin of the Facebook Page you want to connect. Connecting uses Facebook's official login, and Thunder Bot subscribes to your Page's message webhooks. Depending on Meta's current requirements, business verification may be needed for some messaging features — we'll tell you if anything is missing during setup.",
  },
  {
    q: "Which languages does the bot speak?",
    a: "Bengali (both Bangla script and Roman Bangla like “dam koto?”) and English. It automatically matches the language and style each customer writes in, and understands common Bangladeshi shopper shorthand such as “pp”, “dc”, and “cod”.",
  },
  {
    q: "How do my customers pay for orders?",
    a: "Thunder Bot creates cash-on-delivery (COD) orders: the customer confirms in chat, and pays your delivery rider in cash. For courier delivery you can connect your own Steadfast, RedX, or Pathao account from the Couriers page and book parcels directly.",
  },
  {
    q: "How much does Thunder Bot cost?",
    a: "There's a free plan (100 messages/month, 1 Page) and two paid plans: Basic at ৳499/month and Pro at ৳1,499/month, with higher message, conversation, product, and Page limits. See Billing & payments for the full comparison.",
  },
  {
    q: "How do I pay my Thunder Bot subscription?",
    a: "Two ways. If online payment is enabled, click “Pay online” on your invoice and pay with bKash, Nagad, Rocket, or card — activation is automatic. Otherwise, send the amount to the bKash/Nagad/Rocket number shown on your Billing page, click “I've paid”, and enter the TrxID — our team verifies it and your receipt is issued automatically.",
  },
  {
    q: "What happens when I hit my plan limits?",
    a: "You get a warning on your Billing page at 80% usage. At 100%, AI replies pause and you can't add new products or Pages until you upgrade or the next billing cycle begins. Nothing is deleted, and everything resumes automatically.",
  },
  {
    q: "Can I cancel anytime?",
    a: "Yes. Cancel immediately or at the end of your current billing period — with end-of-cycle cancellation you keep full access until the period ends. Our Refund Policy explains when refunds apply.",
  },
  {
    q: "Who can see my customers' chat data?",
    a: "Only you (within your own workspace) and Thunder Nexus staff who need it for support and operations. Page access tokens are stored encrypted, and customer data is never sold or shared with third parties. See the Privacy Policy for the full picture.",
  },
  {
    q: "How do I get help?",
    a: "Click the support widget in the bottom-right corner of any client dashboard page — it's an AI assistant that knows Thunder Bot inside out and can see your workspace context. For billing or account issues, it will point you to the right human.",
  },
];

export default function Faq() {
  return (
    <article>
      <p className="text-xs font-semibold uppercase tracking-wider text-brand-700">Guide</p>
      <h1 className="mt-2 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
        Frequently asked questions
      </h1>
      <p className="mt-4 max-w-2xl text-lg text-slate-600">
        The questions every new merchant asks before switching on the bot.
      </p>

      <div className="mt-10 divide-y divide-slate-200 rounded-2xl border border-slate-200 bg-white shadow-sm">
        {faqs.map((f) => (
          <details key={f.q} className="group px-6 py-5">
            <summary className="cursor-pointer list-none text-base font-semibold text-slate-900 marker:hidden [&::-webkit-details-marker]:hidden">
              <span className="flex items-center justify-between gap-4">
                {f.q}
                <span
                  className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-slate-100 text-lg font-medium text-slate-500 transition-transform group-open:rotate-45"
                  aria-hidden
                >
                  +
                </span>
              </span>
            </summary>
            <p className="mt-3 text-sm leading-relaxed text-slate-600">{f.a}</p>
          </details>
        ))}
      </div>

      <div className="mt-10 flex items-center justify-between border-t border-slate-200 pt-6">
        <Link
          href="/docs/billing-payments"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-brand-700"
        >
          <ArrowLeft className="h-4 w-4" aria-hidden />
          Previous: Billing &amp; payments
        </Link>
      </div>
    </article>
  );
}
