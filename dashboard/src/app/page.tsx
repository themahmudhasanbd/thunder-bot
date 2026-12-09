import Link from "next/link";
import {
  ArrowRight,
  ArrowUpRight,
  Bot,
  Check,
  Database,
  Headset,
  Languages,
  MessageCircle,
  MousePointerClick,
  ShieldCheck,
  Star,
  ShoppingBag,
  X,
  Zap,
} from "lucide-react";
import { PublicNavbar, PublicFooter } from "@/components/PublicNav";
import LandingChatDemo from "@/components/LandingChatDemo";
import { Counter, Marquee, Reveal } from "@/components/landing-motion";

/* Editorial Taste pass — monochrome (#151515 / #EDEDED), Geist + Geist Mono,
   hairlines instead of shadows, 5px rhythm, no accent color. */

const wrap = "mx-auto max-w-[1280px] px-5 md:px-10";
const eyebrow =
  "font-ed-mono text-[11px] font-medium uppercase tracking-[0.08em] text-[rgba(21,21,21,0.68)]";
const h3 =
  "mt-[10px] text-[26px] font-medium leading-[32px] tracking-[-0.01em] text-[#151515] md:text-[32px] md:leading-[36px]";
const body = "text-[15px] leading-[22px] text-[rgba(21,21,21,0.68)]";
const hairline = "border-[rgba(21,21,21,0.14)]";
const btnPrimary =
  "font-ed-mono inline-flex items-center gap-2 rounded-[8px] bg-[#151515] px-[20px] py-[10px] text-[13px] text-[#EDEDED] transition-colors hover:bg-[rgba(21,21,21,0.85)]";
const btnSecondary =
  "font-ed-mono inline-flex items-center gap-2 rounded-[8px] border border-[rgba(21,21,21,0.3)] px-[20px] py-[10px] text-[13px] text-[#151515] transition-colors hover:bg-[rgba(21,21,21,0.05)]";

/* ------------------------------------------------------------------ */

function Hero() {
  return (
    <section className={`border-b ${hairline}`}>
      <div className={`${wrap} grid items-center gap-[50px] py-[65px] md:py-[95px] lg:grid-cols-12`}>
        <div className="lg:col-span-7">
          <span
            className={`font-ed-mono inline-flex items-center gap-2 rounded-full border ${hairline} px-[12px] py-[6px] text-[11px] uppercase tracking-[0.08em] text-[rgba(21,21,21,0.68)]`}
          >
            <Zap className="h-[13px] w-[13px] text-[#151515]" aria-hidden />
            বাংলায় কথা বলে · AI sales assistant for Messenger
          </span>
          <h1 className="mt-[25px] max-w-[560px] text-[34px] font-medium leading-[38px] tracking-[-1.5px] text-[#151515] md:text-[40px] md:leading-[44px]">
            Turn Messenger chats into orders — on autopilot
          </h1>
          <p className={`mt-[20px] max-w-[460px] ${body}`}>
            Thunder Bot answers your Facebook Page instantly — বাংলায় বা English-এ —
            and takes cash-on-delivery orders while you sleep.
          </p>
          <div className="mt-[30px] flex flex-wrap gap-[10px]">
            <a
              href="https://github.com/themahmudhasanbd/thunder-bot"
              target="_blank"
              rel="noreferrer"
              className={btnPrimary}
            >
              Get the code
              <ArrowRight className="h-[15px] w-[15px]" aria-hidden />
            </a>
            <Link href="/docs/getting-started" className={btnSecondary}>
              Read the docs
            </Link>
          </div>
          <p className="mt-[20px] text-[13px] leading-[20px] text-[rgba(21,21,21,0.68)]">
            No hosted service, no sign-up —{" "}
            <span className="font-medium text-[#151515]">you run it yourself</span>, free under
            the MIT license.
          </p>
          <dl className={`mt-[40px] grid max-w-[460px] grid-cols-3 gap-[20px] border-t ${hairline} pt-[25px]`}>
            {[
              ["24/7", "Always replying"],
              ["বাংলা", "Bangla & English"],
              ["<1 min", "Median first reply"],
            ].map(([v, l]) => (
              <div key={l}>
                <dt className="text-[24px] font-medium leading-[28px] tracking-[-0.01em] text-[#151515]">
                  {v}
                </dt>
                <dd className="font-ed-mono mt-[5px] text-[11px] uppercase tracking-[0.06em] text-[rgba(21,21,21,0.68)]">
                  {l}
                </dd>
              </div>
            ))}
          </dl>
        </div>
        <div className="lg:col-span-5">
          <LandingChatDemo />
        </div>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const tickerItems = [
  "বাংলা + English",
  "COD orders",
  "Comment-to-DM",
  "Human handoff",
  "Product catalog",
  "Broadcasts",
  "Open source",
  "24/7 AI replies",
  "Fashion & apparel",
  "Electronics",
  "Cosmetics",
  "Home & living",
];

function Ticker() {
  return (
    <section className={`border-b ${hairline} py-[15px]`}>
      <Marquee speed={38}>
        {tickerItems.map((t) => (
          <span
            key={t}
            className="font-ed-mono mx-[25px] inline-flex items-center gap-[25px] whitespace-nowrap text-[12px] uppercase tracking-[0.06em] text-[rgba(21,21,21,0.68)]"
          >
            {t}
            <span className="text-[rgba(21,21,21,0.35)]">·</span>
          </span>
        ))}
      </Marquee>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const payBadges = ["bKash", "Nagad", "Rocket", "COD"];

const frictionKillers = ["Free & open source", "Self-host on your own server", "বাংলা support"];

function TrustStrip() {
  return (
    <section className={`border-b ${hairline} bg-white`}>
      <div className={`${wrap} py-[50px]`}>
        <Reveal>
          <p className={eyebrow}>Made for Bangladesh&apos;s Messenger sellers</p>
        </Reveal>
        <div className="mt-[25px] flex flex-wrap items-center gap-x-[40px] gap-y-[20px]">
          <Reveal delay={90}>
            <div className="flex flex-wrap items-center gap-[10px]">
              <span className="font-ed-mono text-[11px] uppercase tracking-[0.06em] text-[rgba(21,21,21,0.68)]">
                Pay your way
              </span>
              {payBadges.map((p) => (
                <span
                  key={p}
                  className={`font-ed-mono rounded-full border ${hairline} px-[12px] py-[6px] text-[12px] font-medium text-[#151515]`}
                >
                  {p}
                </span>
              ))}
            </div>
          </Reveal>
          <Reveal delay={160}>
            <div className="flex flex-wrap items-center gap-x-[25px] gap-y-[10px]">
              {frictionKillers.map((f) => (
                <span
                  key={f}
                  className="inline-flex items-center gap-[8px] text-[14px] font-medium text-[#151515]"
                >
                  <Check className="h-[15px] w-[15px]" strokeWidth={2.5} aria-hidden />
                  {f}
                </span>
              ))}
            </div>
          </Reveal>
        </div>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const beforeItems = [
  "A customer asks “দাম কত?” at 2 AM — seen, answered next morning. She's already bought elsewhere.",
  "The same “price?” question, answered by you, all day, every day.",
  "“pp” comments pile up under your boosted post. Nobody follows up.",
];

const afterItems = [
  "Instant Bangla reply at 2 AM — price, delivery info, and a nudge to order.",
  "The AI handles the repeats; tricky chats go to your team with full context.",
  "Every “pp” comment gets a private DM with the product and price — automatically.",
];

function BeforeAfter() {
  return (
    <section>
      <div className={`${wrap} py-16 md:py-24`}>
        <Reveal>
          <p className={eyebrow}>Why it matters</p>
          <h2 className={h3}>Your inbox: before &amp; after</h2>
          <p className={`mt-[15px] max-w-[620px] ${body}`}>
            A typical night for a Messenger seller — and what changes when Thunder Bot is on duty.
          </p>
        </Reveal>
        <div className="mt-[35px] grid gap-[20px] md:grid-cols-2">
          <Reveal delay={80} className="h-full">
            <div className={`h-full rounded-[20px] border ${hairline} bg-white p-[25px] md:p-[35px]`}>
              <p className="font-ed-mono text-[11px] uppercase tracking-[0.08em] text-[rgba(21,21,21,0.68)]">
                Before
              </p>
              <h3 className="mt-[10px] text-[20px] font-medium leading-[24px] text-[#151515]">
                Missed messages, missed sales
              </h3>
              <ul className="mt-[25px] space-y-[20px]">
                {beforeItems.map((b) => (
                  <li key={b} className="flex items-start gap-[12px] text-[15px] leading-[22px] text-[rgba(21,21,21,0.68)]">
                    <X className="mt-[3px] h-[16px] w-[16px] shrink-0 text-[rgba(21,21,21,0.4)]" aria-hidden />
                    {b}
                  </li>
                ))}
              </ul>
            </div>
          </Reveal>
          <Reveal delay={160} className="h-full">
            <div className="h-full rounded-[20px] bg-[#151515] p-[25px] md:p-[35px]">
              <p className="font-ed-mono text-[11px] uppercase tracking-[0.08em] text-[rgba(237,237,237,0.62)]">
                After
              </p>
              <h3 className="mt-[10px] text-[20px] font-medium leading-[24px] text-[#EDEDED]">
                Every chat answered, every order captured
              </h3>
              <ul className="mt-[25px] space-y-[20px]">
                {afterItems.map((a) => (
                  <li key={a} className="flex items-start gap-[12px] text-[15px] leading-[22px] text-[rgba(237,237,237,0.82)]">
                    <Check className="mt-[3px] h-[16px] w-[16px] shrink-0 text-[#EDEDED]" aria-hidden />
                    {a}
                  </li>
                ))}
              </ul>
            </div>
          </Reveal>
        </div>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const commentBullets = [
  {
    title: "Keyword triggers you control",
    body: "“price”, “pp”, “দাম” — or your own words. When a comment matches, the commenter gets a private DM instantly.",
  },
  {
    title: "Ad-aware replies",
    body: "Map each ad to its product, so the DM names the exact item the customer commented on — even across campaigns.",
  },
  {
    title: "Polite by design",
    body: "At most one DM per person per day, your own Page's comments are ignored, and every send is logged for you to audit.",
  },
];

function CommentToDM() {
  return (
    <section className={`border-y ${hairline} bg-white`}>
      <div className={`${wrap} grid items-center gap-[50px] py-16 md:py-24 lg:grid-cols-2`}>
        <Reveal>
          <div>
            <p className={eyebrow}>Comment automation</p>
            <h2 className={h3}>Turn comments into conversations that sell</h2>
            <p className={`mt-[15px] max-w-[480px] ${body}`}>
              Someone types “pp” under your post at midnight. By 12:01 they have the price,
              the product, and a path to order — in their inbox, without you lifting a finger.
            </p>
            <ul className="mt-[35px] space-y-[25px]">
              {commentBullets.map((c, i) => (
                <li key={c.title}>
                  <Reveal delay={i * 90} y={18}>
                    <div className="flex items-start gap-[15px]">
                      <span className="flex h-[35px] w-[35px] shrink-0 items-center justify-center rounded-[8px] bg-[#151515] text-[#EDEDED]">
                        <MousePointerClick className="h-[16px] w-[16px]" aria-hidden />
                      </span>
                      <div>
                        <h3 className="text-[15px] font-medium text-[#151515]">{c.title}</h3>
                        <p className="mt-[5px] text-[14px] leading-[21px] text-[rgba(21,21,21,0.68)]">{c.body}</p>
                      </div>
                    </div>
                  </Reveal>
                </li>
              ))}
            </ul>
          </div>
        </Reveal>
        <Reveal delay={120}>
          <div aria-label="Comment to DM example" className="mx-auto w-full max-w-[460px]">
            <div className={`rounded-[10px] border ${hairline} bg-white p-[20px]`}>
              <p className="font-ed-mono text-[11px] uppercase tracking-[0.08em] text-[rgba(21,21,21,0.68)]">
                Facebook comment
              </p>
              <div className={`mt-[15px] flex items-start gap-[12px] rounded-[10px] border ${hairline} bg-[#EDEDED] p-[12px]`}>
                <span className="flex h-[35px] w-[35px] shrink-0 items-center justify-center rounded-full bg-[#D9D9D9] text-[14px] font-medium text-[#151515]">
                  র
                </span>
                <div>
                  <p className="text-[14px] font-medium text-[#151515]">
                    Rahim Uddin{" "}
                    <span className="font-ed-mono ml-[5px] text-[11px] font-normal text-[rgba(21,21,21,0.68)]">2m</span>
                  </p>
                  <p className="text-[14px] text-[#151515]">pp</p>
                </div>
              </div>
              <div className="my-[20px] flex items-center gap-[15px]" aria-hidden>
                <div className={`h-px flex-1 bg-[rgba(21,21,21,0.14)]`} />
                <span className="font-ed-mono rounded-full bg-[#151515] px-[12px] py-[5px] text-[11px] text-[#EDEDED]">
                  auto-DM in seconds
                </span>
                <div className="h-px flex-1 bg-[rgba(21,21,21,0.14)]" />
              </div>
              <p className="font-ed-mono text-[11px] uppercase tracking-[0.08em] text-[rgba(21,21,21,0.68)]">
                Private Messenger reply
              </p>
              <div className="mt-[15px] space-y-[10px] text-[14px]">
                <div className="max-w-[90%] rounded-[10px] rounded-tl-[4px] bg-[rgba(21,21,21,0.08)] px-[14px] py-[10px] text-[#151515]">
                  Thanks for your interest!
                </div>
                <div className="ml-auto max-w-[90%] rounded-[10px] rounded-tr-[4px] bg-[#151515] px-[14px] py-[10px] text-[#EDEDED]">
                  This is our best-selling watch — ৳২,৪৯৯ with cash on delivery. Want me to place
                  the order for you?
                </div>
              </div>
            </div>
          </div>
        </Reveal>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const features = [
  {
    icon: MessageCircle,
    title: "Messenger automation",
    body: "Connect your Facebook Page and every incoming chat gets an instant, on-brand reply — day or night.",
  },
  {
    icon: Languages,
    title: "বাংলা & English AI replies",
    body: "The AI matches your customer's language automatically — fluent Bengali, fluent English, same personality.",
  },
  {
    icon: Database,
    title: "Product catalog",
    body: "Point Thunder Bot at your catalog and it recommends real products with real prices, never hallucinations.",
  },
  {
    icon: ShoppingBag,
    title: "COD orders",
    body: "Customers place cash-on-delivery orders right inside the chat. Order details land in your dashboard.",
  },
  {
    icon: Headset,
    title: "Human handoff",
    body: "When the AI can't help, it hands the chat to your team with full context — no repeated questions.",
  },
  {
    icon: Bot,
    title: "One dashboard",
    body: "Every workspace, page, conversation, and order in a single clean panel. Your team sees it all.",
  },
];

function Features() {
  return (
    <section id="features">
      <div className={`${wrap} py-16 md:py-24`}>
        <Reveal>
          <p className={eyebrow}>Features</p>
          <h2 className={h3}>Everything you need to sell on Messenger</h2>
          <p className={`mt-[15px] max-w-[620px] ${body}`}>
            One connection, and your Page starts behaving like your best salesperson — tireless,
            polite, and fluent in your customers&apos; language.
          </p>
        </Reveal>
        <div className="mt-[35px] grid gap-[20px] sm:grid-cols-2 lg:grid-cols-3">
          {features.map((f, i) => (
            <Reveal key={f.title} delay={(i % 3) * 90} y={20}>
              <div className={`h-full rounded-[10px] border ${hairline} bg-white p-[25px]`}>
                <f.icon className="h-[20px] w-[20px] text-[#151515]" strokeWidth={1.75} aria-hidden />
                <h3 className="mt-[20px] text-[17px] font-medium leading-[22px] text-[#151515]">
                  {f.title}
                </h3>
                <p className="mt-[8px] text-[14px] leading-[21px] text-[rgba(21,21,21,0.68)]">{f.body}</p>
              </div>
            </Reveal>
          ))}
        </div>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const steps = [
  {
    n: "01",
    title: "Get the code",
    body: "Clone the bot and the dashboard from GitHub — both are free and MIT-licensed.",
  },
  {
    n: "02",
    title: "Deploy it & connect your Page",
    body: "Run it on your own server, link your Facebook Page, add your catalog, and set the bot's persona and FAQs.",
  },
  {
    n: "03",
    title: "Let it sell while you sleep",
    body: "The AI answers, recommends, and takes COD orders 24/7. You only step in when it hands a chat to you.",
  },
];

function HowItWorks() {
  return (
    <section id="how" className={`border-y ${hairline} bg-white`}>
      <div className={`${wrap} py-16 md:py-24`}>
        <Reveal>
          <p className={eyebrow}>How it works</p>
          <h2 className={h3}>Go live in minutes</h2>
          <p className={`mt-[15px] max-w-[620px] ${body}`}>
            Self-hosted, on your own server. Three steps and your Page is selling.
          </p>
        </Reveal>
        <div className="mt-[35px]">
          {steps.map((s, i) => (
            <Reveal key={s.n} delay={i * 90} y={18}>
              <div
                className={`grid gap-[10px] border-t ${hairline} py-[25px] md:grid-cols-[80px_1fr_1.4fr] md:items-baseline md:gap-[25px]`}
              >
                <span className="font-ed-mono text-[13px] text-[rgba(21,21,21,0.68)]">{s.n}</span>
                <h3 className="text-[17px] font-medium leading-[22px] text-[#151515]">{s.title}</h3>
                <p className="text-[14px] leading-[21px] text-[rgba(21,21,21,0.68)]">{s.body}</p>
              </div>
            </Reveal>
          ))}
          <div className={`border-t ${hairline}`} />
        </div>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const stats = [
  { v: <span>100%</span>, l: "free & open source" },
  { v: <Counter to={10000} />, l: "messages a month on autopilot" },
  { v: <Counter to={1000} />, l: "products in a single catalog" },
  { v: <span>24/7</span>, l: "AI replies, day and night" },
];

function StatBand() {
  return (
    <section className="bg-[#151515]">
      <div className={`${wrap} py-[60px] md:py-[70px]`}>
        <dl className="grid grid-cols-2 gap-[35px] lg:grid-cols-4">
          {stats.map((s, i) => (
            <Reveal key={s.l} delay={i * 90} y={18}>
              <div>
                <dt className="text-[40px] font-medium leading-[44px] tracking-[-0.02em] text-[#EDEDED] md:text-[48px] md:leading-[48px]">
                  {s.v}
                </dt>
                <dd className="font-ed-mono mt-[10px] text-[11px] uppercase tracking-[0.06em] text-[rgba(237,237,237,0.62)]">
                  {s.l}
                </dd>
              </div>
            </Reveal>
          ))}
        </dl>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const repoUrl = "https://github.com/themahmudhasanbd/thunder-bot";

function OpenSource() {
  return (
    <section id="open-source">
      <div className={`${wrap} py-16 md:py-24`}>
        <Reveal>
          <div className="flex flex-wrap items-center gap-[15px]">
            <p className={eyebrow}>Open source</p>
            <span
              className={`font-ed-mono rounded-full border ${hairline} px-[10px] py-[4px] text-[11px] text-[rgba(21,21,21,0.68)]`}
            >
              MIT license
            </span>
          </div>
          <h2 className={h3}>Free forever — because it&apos;s open source</h2>
          <p className={`mt-[15px] max-w-[620px] ${body}`}>
            Thunder Bot is now fully open source under the MIT license. No plans, no
            subscriptions, no usage caps — self-host it on your own server and it&apos;s yours.
          </p>
        </Reveal>
        <Reveal delay={100}>
          <div
            className={`mt-[35px] rounded-[10px] border ${hairline} bg-white p-[25px] md:p-[35px]`}
          >
            <div className="flex flex-wrap items-start justify-between gap-[25px]">
              <div className="max-w-[560px]">
                <p className="font-ed-mono text-[11px] uppercase tracking-[0.06em] text-[rgba(21,21,21,0.68)]">
                  One repository · Laravel bot + Next.js dashboard
                </p>
                <h3 className="mt-[15px] break-all text-[20px] font-medium leading-[24px] text-[#151515]">
                  themahmudhasanbd/thunder-bot
                </h3>
                <p className="mt-[8px] text-[14px] leading-[21px] text-[rgba(21,21,21,0.68)]">
                  The whole project in a single GitHub repo — the Messenger bot (Laravel API)
                  at the root, and this dashboard (Next.js) under{" "}
                  <span className="font-ed-mono text-[13px] text-[#151515]">/dashboard</span>.
                  Clone it, self-host it, make it yours.
                </p>
              </div>
              <div className="flex flex-col gap-[10px]">
                <a
                  href={repoUrl}
                  target="_blank"
                  rel="noreferrer"
                  className={btnPrimary}
                >
                  View the repo
                  <ArrowUpRight className="h-[15px] w-[15px]" aria-hidden />
                </a>
                <a
                  href={repoUrl}
                  target="_blank"
                  rel="noreferrer"
                  className={btnSecondary}
                >
                  <Star className="h-[15px] w-[15px]" aria-hidden />
                  Star on GitHub
                </a>
              </div>
            </div>
          </div>
        </Reveal>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const safetyFaq = [
  {
    q: "Will automation get my Page restricted?",
    a: "Thunder Bot talks to Facebook through Meta's official Messenger Platform APIs — the same webhooks and endpoints Meta documents for businesses. No password sharing, no unofficial browser plugins, no grey-area tricks. And you stay in control: every automation keeps an activity log, and you can disconnect a Page at any time.",
  },
  {
    q: "What if the AI says something wrong?",
    a: "You write the fallback reply it uses when it's unsure, and human handoff passes tricky chats to your team with the full conversation attached — so it asks for help instead of guessing.",
  },
  {
    q: "Will my customers get spammed?",
    a: "No. Broadcasts are throttled, comment auto-DMs go to each person at most once a day, and you can see everything the bot sent in your dashboard.",
  },
];

function FaqList({
  items,
  delayStep = 90,
}: {
  items: { q: string; a: string }[];
  delayStep?: number;
}) {
  return (
    <div>
      {items.map((f, i) => (
        <Reveal key={f.q} delay={i * delayStep} y={16}>
          <details className={`group border-t ${hairline} py-[20px]`}>
            <summary className="flex cursor-pointer list-none items-center justify-between gap-[20px] text-[15px] font-medium text-[#151515] [&::-webkit-details-marker]:hidden">
              {f.q}
              <span
                className="font-ed-mono shrink-0 text-[16px] font-normal text-[rgba(21,21,21,0.68)] transition-transform group-open:rotate-45"
                aria-hidden
              >
                +
              </span>
            </summary>
            <p className="mt-[10px] max-w-[640px] text-[14px] leading-[22px] text-[rgba(21,21,21,0.68)]">
              {f.a}
            </p>
          </details>
        </Reveal>
      ))}
      <div className={`border-t ${hairline}`} />
    </div>
  );
}

function SafeForPage() {
  return (
    <section className={`border-t ${hairline} bg-white`}>
      <div className={`${wrap} grid items-start gap-[40px] py-16 md:py-24 lg:grid-cols-[1fr_1.4fr]`}>
        <Reveal>
          <div>
            <span className="flex h-[45px] w-[45px] items-center justify-center rounded-[10px] bg-[#151515] text-[#EDEDED]">
              <ShieldCheck className="h-[20px] w-[20px]" strokeWidth={1.75} aria-hidden />
            </span>
            <h2 className="mt-[25px] text-[26px] font-medium leading-[32px] tracking-[-0.01em] text-[#151515] md:text-[32px] md:leading-[36px]">
              Safe for your Page
            </h2>
            <p className={`mt-[15px] max-w-[420px] ${body}`}>
              Your Facebook Page is your business. Thunder Bot is built to protect it —
              official APIs only, throttled automation, and you in control at every step.
            </p>
          </div>
        </Reveal>
        <FaqList items={safetyFaq} />
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

const faqTeaser = [
  {
    q: "Which languages does the bot speak?",
    a: "Bengali (Bangla script and Roman Bangla like “dam koto?”) and English — it matches each customer's language automatically.",
  },
  {
    q: "How do my customers pay for orders?",
    a: "Thunder Bot creates cash-on-delivery orders in chat; the customer pays your rider in cash. Courier integrations available for delivery.",
  },
  {
    q: "Is it safe for my Facebook Page?",
    a: "Yes — Thunder Bot uses Meta's official Messenger APIs, never asks for your Facebook password, and every automation is throttled and logged. See the safety notes above.",
  },
  {
    q: "Is Thunder Bot really free?",
    a: "Yes — Thunder Bot is free and open source under the MIT license. There are no plans, subscriptions, or usage caps. Self-host it on your own server and use it as much as you like.",
  },
  {
    q: "Where can I get the source code?",
    a: "On GitHub — the bot (Laravel) and this dashboard (Next.js) live together in one public repository. See the open-source section above.",
  },
];

function FaqTeaser() {
  return (
    <section className={`border-t ${hairline}`}>
      <div className="mx-auto max-w-[820px] px-5 py-16 md:py-24">
        <Reveal>
          <p className={eyebrow}>FAQ</p>
          <h2 className={h3}>Questions, answered</h2>
        </Reveal>
        <div className="mt-[35px]">
          <FaqList items={faqTeaser} delayStep={70} />
        </div>
        <Reveal delay={100}>
          <div className="mt-[30px]">
            <Link
              href="/docs/faq"
              className="font-ed-mono inline-flex items-center gap-[8px] text-[13px] font-medium text-[#151515] underline decoration-[rgba(21,21,21,0.35)] underline-offset-4 hover:decoration-[#151515]"
            >
              Read all FAQs
              <ArrowRight className="h-[15px] w-[15px]" aria-hidden />
            </Link>
          </div>
        </Reveal>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

function FinalCta() {
  return (
    <section className="pb-[65px] pt-[5px] md:pb-[95px]">
      <div className={wrap}>
        <Reveal>
          <div className="rounded-[20px] bg-[#151515] px-[25px] py-[60px] text-center md:py-[80px]">
            <h2 className="mx-auto max-w-[560px] text-[26px] font-medium leading-[32px] tracking-[-0.01em] text-[#EDEDED] md:text-[32px] md:leading-[36px]">
              Your customers are already on Messenger. Meet them there
            </h2>
            <p className="mx-auto mt-[15px] max-w-[440px] text-[15px] leading-[22px] text-[rgba(237,237,237,0.62)]">
              Get the code, run it on your own server, and let Thunder Bot handle the chats — you handle the growth.
            </p>
            <div className="mt-[30px] flex flex-wrap items-center justify-center gap-[10px]">
              <a
                href="https://github.com/themahmudhasanbd/thunder-bot"
                target="_blank"
                rel="noreferrer"
                className="font-ed-mono inline-flex items-center gap-2 rounded-[8px] bg-[#EDEDED] px-[20px] py-[10px] text-[13px] font-medium text-[#151515] transition-colors hover:bg-white"
              >
                Get the code
                <ArrowRight className="h-[15px] w-[15px]" aria-hidden />
              </a>
              <Link
                href="/docs"
                className="font-ed-mono inline-flex items-center rounded-[8px] border border-[rgba(237,237,237,0.35)] px-[20px] py-[10px] text-[13px] text-[#EDEDED] transition-colors hover:bg-[rgba(237,237,237,0.08)]"
              >
                Explore docs
              </Link>
            </div>
          </div>
        </Reveal>
      </div>
    </section>
  );
}

/* ------------------------------------------------------------------ */

export default function LandingPage() {
  return (
    <div className="ed font-ed min-h-screen">
      <PublicNavbar />
      <main>
        <Hero />
        <Ticker />
        <TrustStrip />
        <BeforeAfter />
        <CommentToDM />
        <Features />
        <HowItWorks />
        <StatBand />
        <OpenSource />
        <SafeForPage />
        <FaqTeaser />
        <FinalCta />
      </main>
      <PublicFooter />
    </div>
  );
}
