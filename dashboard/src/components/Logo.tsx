import { Zap } from "lucide-react";
import { cn } from "@/lib/cn";

export function LogoMark({ className }: { className?: string }) {
  return (
    <span
      className={cn(
        "flex h-9 w-9 items-center justify-center rounded-lg bg-brand-700 text-white shadow-sm",
        className
      )}
      aria-hidden
    >
      <Zap className="h-5 w-5" strokeWidth={2.5} />
    </span>
  );
}

export function BrandLockup({ compact = false }: { compact?: boolean }) {
  return (
    <span className="flex items-center gap-2.5">
      <LogoMark />
      {!compact && (
        <span className="leading-tight">
          <span className="block text-[15px] font-bold tracking-tight text-slate-900">Thunder Bot</span>
          <span className="block text-[11px] font-medium text-slate-500">by Thunder Nexus</span>
        </span>
      )}
    </span>
  );
}
