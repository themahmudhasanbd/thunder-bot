"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  BarChart3,
  CreditCard,
  Database,
  Globe,
  FlaskConical,
  HandHelping,
  LayoutDashboard,
  Megaphone,
  MessageCircleQuestion,
  Truck,
  TicketPercent,
  ShoppingCart,
  Wallet,
  Zap,
  MessagesSquare,
  Settings,
  ShoppingBag,
} from "lucide-react";
import { useAuth } from "@/lib/auth";
import { api } from "@/lib/api";
import { unwrapKey, type ClientHandoff } from "@/lib/domain";
import { AppShell, type NavItem } from "@/components/AppShell";
import { SupportAgent } from "@/components/SupportAgent";
import { Spinner } from "@/components/ui/Spinner";

const baseNav: NavItem[] = [
  { label: "Overview", href: "/client", icon: LayoutDashboard },
  { label: "Facebook Pages", href: "/client/pages", icon: Globe },
  { label: "Product Source", href: "/client/product-source", icon: Database },
  { label: "Conversations", href: "/client/conversations", icon: MessagesSquare },
  { label: "Handoffs", href: "/client/handoffs", icon: HandHelping },
  { label: "Orders", href: "/client/orders", icon: ShoppingBag },
  { label: "Unanswered", href: "/client/unanswered", icon: MessageCircleQuestion },
  { label: "Broadcasts", href: "/client/broadcasts", icon: Megaphone },
  { label: "Automations", href: "/client/automations", icon: Zap },
  { label: "Couriers", href: "/client/couriers", icon: Truck },
  { label: "Coupons", href: "/client/coupons", icon: TicketPercent },
  { label: "Payments", href: "/client/payments", icon: Wallet },
  { label: "Carts", href: "/client/carts", icon: ShoppingCart },
  { label: "Analytics", href: "/client/analytics", icon: BarChart3 },
  { label: "Billing", href: "/client/billing", icon: CreditCard },
  { label: "Playground", href: "/client/playground", icon: FlaskConical },
  { label: "Settings", href: "/client/settings", icon: Settings },
];

export default function ClientLayout({ children }: { children: React.ReactNode }) {
  const { user, ready, logout } = useAuth();
  const router = useRouter();
  const [handoffCount, setHandoffCount] = useState(0);

  useEffect(() => {
    if (!ready) return;
    if (!user) router.replace("/login");
    else if (user.role !== "client") router.replace("/admin");
  }, [ready, user, router]);

  // Best-effort open-handoff badge; never blocks navigation.
  useEffect(() => {
    if (!ready || !user || user.role !== "client") return;
    let alive = true;
    (async () => {
      try {
        const res = await api<unknown>("/api/client/handoffs");
        if (!alive) return;
        const rows = unwrapKey<ClientHandoff>(res, ["handoffs"]);
        setHandoffCount(rows.filter((r) => (r.status ?? "open").toLowerCase() !== "resolved").length);
      } catch {
        /* endpoint may not exist yet — no badge */
      }
    })();
    return () => {
      alive = false;
    };
  }, [ready, user]);

  if (!ready || !user || user.role !== "client") {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Spinner />
      </div>
    );
  }

  const nav = baseNav.map((item) =>
    item.href === "/client/handoffs" ? { ...item, badge: handoffCount } : item
  );

  return (
    <AppShell nav={nav} user={user} onLogout={logout}>
      {children}
      <SupportAgent />
    </AppShell>
  );
}
