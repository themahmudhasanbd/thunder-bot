import { CalendarDays } from "lucide-react";
import { PublicNavbar, PublicFooter } from "@/components/PublicNav";

export function PolicyShell({
  eyebrow,
  title,
  updated,
  children,
}: {
  eyebrow: string;
  title: string;
  updated: string;
  children: React.ReactNode;
}) {
  return (
    <div className="min-h-screen bg-white font-sans">
      <PublicNavbar />
      <main className="mx-auto max-w-3xl px-4 pb-20 pt-12 sm:px-6 lg:pt-16">
        <span className="inline-flex items-center rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold uppercase tracking-wider text-brand-800 ring-1 ring-inset ring-brand-200">
          {eyebrow}
        </span>
        <h1 className="mt-4 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
          {title}
        </h1>
        <p className="mt-3 flex items-center gap-1.5 text-sm text-slate-500">
          <CalendarDays className="h-4 w-4" aria-hidden />
          Last updated: {updated}
        </p>
        <div className="policy-body mt-8 border-t border-slate-100 pt-2">{children}</div>
      </main>
      <PublicFooter />
    </div>
  );
}
