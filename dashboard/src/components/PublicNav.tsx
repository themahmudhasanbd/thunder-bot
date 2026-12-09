"use client";

import { useState } from "react";
import Link from "next/link";
import { Menu, Star, X, Zap } from "lucide-react";
import { cn } from "@/lib/cn";

const navLinks = [
  { href: "/docs", label: "Docs" },
  { href: "https://github.com/themahmudhasanbd/thunder-bot", label: "GitHub" },
  { href: "/terms", label: "Terms" },
];

function PublicLockup({ dark = false }: { dark?: boolean }) {
  return (
    <span className="flex items-center gap-[10px]">
      <span
        className={cn(
          "flex h-[35px] w-[35px] items-center justify-center rounded-[8px]",
          dark ? "bg-[#EDEDED] text-[#151515]" : "bg-[#151515] text-[#EDEDED]"
        )}
        aria-hidden
      >
        <Zap className="h-[18px] w-[18px]" strokeWidth={2.25} />
      </span>
      <span className="leading-tight">
        <span
          className={cn(
            "block text-[15px] font-medium tracking-[-0.01em]",
            dark ? "text-[#EDEDED]" : "text-[#151515]"
          )}
        >
          Thunder Bot
        </span>
        <span
          className={cn(
            "font-ed-mono block text-[10px] uppercase tracking-[0.06em]",
            dark ? "text-[rgba(237,237,237,0.62)]" : "text-[rgba(21,21,21,0.68)]"
          )}
        >
          by Thunder Nexus
        </span>
      </span>
    </span>
  );
}

export function PublicNavbar() {
  const [open, setOpen] = useState(false);
  return (
    <header className="sticky top-0 z-40 border-b border-[rgba(21,21,21,0.14)] bg-[rgba(237,237,237,0.85)] backdrop-blur-[16px]">
      <div className="mx-auto flex h-[65px] max-w-[1280px] items-center justify-between px-5 md:px-10">
        <Link href="/" aria-label="Thunder Bot home">
          <PublicLockup />
        </Link>
        <nav
          className="font-ed-mono hidden items-center gap-[30px] text-[13px] md:flex"
          aria-label="Sections"
        >
          {navLinks.map((l) => (
            <Link
              key={l.href}
              href={l.href}
              className="text-[rgba(21,21,21,0.68)] transition-colors hover:text-[#151515]"
            >
              {l.label}
            </Link>
          ))}
        </nav>
        <div className="hidden items-center md:flex">
          <a
            href="https://github.com/themahmudhasanbd/thunder-bot"
            target="_blank"
            rel="noreferrer"
            className="font-ed-mono mr-[10px] inline-flex items-center gap-[7px] rounded-full border border-[rgba(21,21,21,0.3)] px-[14px] py-[9px] text-[13px] text-[#151515] transition-colors hover:bg-[rgba(21,21,21,0.05)]"
          >
            <Star className="h-[14px] w-[14px]" aria-hidden />
            Star
          </a>
          <a
            href="https://github.com/themahmudhasanbd/thunder-bot"
            target="_blank"
            rel="noreferrer"
            className="font-ed-mono rounded-[8px] bg-[#151515] px-[16px] py-[10px] text-[13px] text-[#EDEDED] transition-colors hover:bg-[rgba(21,21,21,0.85)]"
          >
            Get the code
          </a>
        </div>
        <button
          type="button"
          className="rounded-[8px] p-[8px] text-[#151515] transition-colors hover:bg-[rgba(21,21,21,0.05)] md:hidden"
          aria-label={open ? "Close menu" : "Open menu"}
          aria-expanded={open}
          onClick={() => setOpen((v) => !v)}
        >
          {open ? <X className="h-[20px] w-[20px]" /> : <Menu className="h-[20px] w-[20px]" />}
        </button>
      </div>
      <div
        className={cn(
          "border-t border-[rgba(21,21,21,0.14)] bg-[rgba(237,237,237,0.95)] backdrop-blur-[16px] md:hidden",
          open ? "block" : "hidden"
        )}
      >
        <nav className="mx-auto flex max-w-[1280px] flex-col px-5 py-[15px]" aria-label="Mobile">
          {navLinks.map((l) => (
            <Link
              key={l.href}
              href={l.href}
              onClick={() => setOpen(false)}
              className="font-ed-mono border-b border-[rgba(21,21,21,0.08)] py-[12px] text-[13px] text-[#151515]"
            >
              {l.label}
            </Link>
          ))}
          <a
            href="https://github.com/themahmudhasanbd/thunder-bot"
            target="_blank"
            rel="noreferrer"
            className="font-ed-mono flex items-center gap-[8px] border-b border-[rgba(21,21,21,0.08)] py-[12px] text-[13px] text-[#151515]"
          >
            <Star className="h-[14px] w-[14px]" aria-hidden />
            Star on GitHub
          </a>
          <div className="mt-[15px] pb-[5px]">
            <a
              href="https://github.com/themahmudhasanbd/thunder-bot"
              target="_blank"
              rel="noreferrer"
              className="font-ed-mono block rounded-[8px] bg-[#151515] px-[16px] py-[10px] text-center text-[13px] text-[#EDEDED]"
            >
              Get the code
            </a>
          </div>
        </nav>
      </div>
    </header>
  );
}

const footerCols: { title: string; links: { href: string; label: string }[] }[] = [
  {
    title: "Product",
    links: [
      { href: "/docs", label: "Documentation" },
      { href: "/docs/getting-started", label: "Getting started" },
      { href: "/docs/ai-chat", label: "AI chat assistant" },
      { href: "/docs/mcp", label: "MCP (AI access)" },
      { href: "https://github.com/themahmudhasanbd/thunder-bot", label: "Open source on GitHub" },
      { href: "/docs/faq", label: "FAQ" },
    ],
  },
  {
    title: "Company",
    links: [
      { href: "/", label: "Home" },
      { href: "https://github.com/themahmudhasanbd/thunder-bot", label: "GitHub" },
      { href: "https://thundernexus.com", label: "Thunder Nexus" },
    ],
  },
  {
    title: "Legal",
    links: [
      { href: "/terms", label: "Terms of Service" },
      { href: "/privacy", label: "Privacy Policy" },
      { href: "/refund", label: "Refund Policy" },
    ],
  },
];

export function PublicFooter() {
  return (
    <footer className="bg-[#151515]">
      <div className="mx-auto grid max-w-[1280px] gap-[40px] px-5 py-[60px] md:grid-cols-[1.2fr_2fr] md:px-10">
        <div>
          <PublicLockup dark />
          <p className="mt-[20px] max-w-[300px] text-[14px] leading-[22px] text-[rgba(237,237,237,0.62)]">
            AI sales assistant for Facebook Messenger. Answers in বাংলা &amp; English, takes
            COD orders, hands off to your team. Built by Thunder Nexus.
          </p>
          <p className="font-ed-mono mt-[20px] text-[11px] uppercase tracking-[0.06em] text-[rgba(237,237,237,0.62)]">
            Free &amp; open source · MIT
          </p>
        </div>
        <nav className="grid grid-cols-2 gap-[35px] sm:grid-cols-3" aria-label="Footer">
          {footerCols.map((col) => (
            <div key={col.title}>
              <p className="font-ed-mono text-[11px] uppercase tracking-[0.08em] text-[rgba(237,237,237,0.62)]">
                {col.title}
              </p>
              <ul className="mt-[20px] space-y-[12px]">
                {col.links.map((l) => (
                  <li key={l.href + l.label}>
                    <Link
                      href={l.href}
                      className="text-[14px] text-[rgba(237,237,237,0.82)] transition-colors hover:text-white"
                    >
                      {l.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </nav>
      </div>
      <div className="border-t border-[rgba(237,237,237,0.16)]">
        <div className="font-ed-mono mx-auto flex max-w-[1280px] flex-col justify-between gap-[8px] px-5 py-[20px] text-[11px] text-[rgba(237,237,237,0.62)] sm:flex-row md:px-10">
          <p>© 2026 Thunder Nexus. All rights reserved.</p>
          <p>Thunder Bot documentation &amp; policies</p>
        </div>
      </div>
    </footer>
  );
}
