"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { cn } from "@/lib/cn";

export const docsNav = [
  { href: "/docs", label: "Overview" },
  { href: "/docs/getting-started", label: "Getting started" },
  { href: "/docs/ai-chat", label: "AI chat assistant" },
  { href: "/docs/billing-payments", label: "Billing & payments" },
  { href: "/docs/faq", label: "FAQ" },
  { href: "/docs/mcp", label: "MCP (AI access)" },
];

export function DocsSidebar() {
  const pathname = usePathname();
  return (
    <nav aria-label="Documentation" className="flex gap-1 overflow-x-auto lg:flex-col lg:overflow-visible">
      {docsNav.map((item) => {
        const active =
          item.href === "/docs" ? pathname === "/docs" : pathname.startsWith(item.href);
        return (
          <Link
            key={item.href}
            href={item.href}
            aria-current={active ? "page" : undefined}
            className={cn(
              "whitespace-nowrap rounded-lg px-3.5 py-2 text-sm font-medium transition-colors",
              active
                ? "bg-brand-50 text-brand-800 ring-1 ring-inset ring-brand-200"
                : "text-slate-600 hover:bg-slate-100 hover:text-slate-900"
            )}
          >
            {item.label}
          </Link>
        );
      })}
    </nav>
  );
}
