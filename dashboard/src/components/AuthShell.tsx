import Link from "next/link";
import { Check } from "lucide-react";
import { LogoMark } from "@/components/Logo";

const highlights = [
  "AI replies in বাংলা & English, 24/7",
  "COD orders straight from Messenger",
  "One dashboard for pages, orders & billing",
];

export function AuthShell({
  title,
  subtitle,
  children,
}: {
  title: string;
  subtitle: string;
  children: React.ReactNode;
}) {
  return (
    <div className="flex min-h-screen bg-white font-sans">
      {/* Brand panel */}
      <aside className="relative hidden w-[44%] overflow-hidden bg-brand-950 lg:block">
        <div aria-hidden className="auth-panel-texture absolute inset-0 opacity-50" />
        <div
          aria-hidden
          className="absolute -right-32 -top-32 h-96 w-96 rounded-full bg-brand-700/40 blur-3xl"
        />
        <div
          aria-hidden
          className="absolute -bottom-40 -left-24 h-96 w-96 rounded-full bg-brand-500/20 blur-3xl"
        />
        <div className="relative flex h-full flex-col justify-between p-10 xl:p-14">
          <Link href="/" aria-label="Thunder Bot home" className="flex items-center gap-2.5">
            <LogoMark />
            <span className="leading-tight">
              <span className="block text-[15px] font-bold tracking-tight text-white">Thunder Bot</span>
              <span className="block text-[11px] font-medium text-brand-300">by Thunder Nexus</span>
            </span>
          </Link>
          <div>
            <h2 className="max-w-sm text-3xl font-bold leading-tight tracking-tight text-white xl:text-4xl">
              Your Messenger store, on autopilot.
            </h2>
            <ul className="mt-8 space-y-4">
              {highlights.map((h) => (
                <li key={h} className="flex items-center gap-3 text-[15px] text-brand-100">
                  <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-white/10 ring-1 ring-inset ring-white/20">
                    <Check className="h-3.5 w-3.5 text-white" strokeWidth={3} aria-hidden />
                  </span>
                  {h}
                </li>
              ))}
            </ul>
          </div>
          <p className="text-xs text-brand-300/80">
            Trusted by Messenger sellers across Bangladesh.
          </p>
        </div>
      </aside>

      {/* Form column */}
      <main className="flex flex-1 flex-col">
        <div className="flex items-center justify-between px-6 py-5 sm:px-10 lg:hidden">
          <Link href="/" aria-label="Thunder Bot home" className="flex items-center gap-2.5">
            <LogoMark />
            <span className="text-[15px] font-bold tracking-tight text-slate-900">Thunder Bot</span>
          </Link>
          <Link href="/" className="text-sm font-medium text-slate-500 hover:text-brand-700">
            ← Back home
          </Link>
        </div>
        <div className="flex flex-1 items-center justify-center px-4 py-10 sm:px-6">
          <div className="w-full max-w-sm">
            <h1 className="text-2xl font-bold tracking-tight text-slate-900">{title}</h1>
            <p className="mt-1.5 text-sm text-slate-500">{subtitle}</p>
            <div className="mt-7">{children}</div>
          </div>
        </div>
        <p className="px-6 pb-6 text-center text-xs text-slate-400">
          Protected by Thunder Nexus ·{" "}
          <Link href="/terms" className="hover:text-brand-700">Terms</Link> ·{" "}
          <Link href="/privacy" className="hover:text-brand-700">Privacy</Link>
        </p>
      </main>
    </div>
  );
}
