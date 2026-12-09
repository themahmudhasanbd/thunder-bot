"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";
import {
  BarChart3,
  Building2,
  CreditCard,
  HandHelping,
  LayoutDashboard,
  ListChecks,
  MessagesSquare,
  Plug2,
  Receipt,
  Repeat,
  ShoppingBag,
  Users,
} from "lucide-react";
import { useAuth } from "@/lib/auth";
import { AppShell, type NavItem } from "@/components/AppShell";
import { Spinner } from "@/components/ui/Spinner";

const adminNav: NavItem[] = [
  { label: "Overview", href: "/admin", icon: LayoutDashboard },
  { label: "Workspaces", href: "/admin/workspaces", icon: Building2 },
  { label: "Conversations", href: "/admin/conversations", icon: MessagesSquare },
  { label: "Handoffs", href: "/admin/handoffs", icon: HandHelping },
  { label: "Orders", href: "/admin/orders", icon: ShoppingBag },
  { label: "Users", href: "/admin/users", icon: Users },
  { label: "Queue", href: "/admin/queue", icon: ListChecks },
  { label: "Adapters", href: "/admin/adapters", icon: Plug2 },
  { label: "Plans", href: "/admin/plans", icon: CreditCard },
  { label: "Subscriptions", href: "/admin/subscriptions", icon: Repeat },
  { label: "Billing", href: "/admin/billing", icon: Receipt },
  { label: "Analytics", href: "/admin/analytics", icon: BarChart3 },
];

export default function AdminLayout({ children }: { children: React.ReactNode }) {
  const { user, ready, logout } = useAuth();
  const router = useRouter();

  useEffect(() => {
    if (!ready) return;
    if (!user) router.replace("/login");
    else if (user.role !== "admin") router.replace("/client");
  }, [ready, user, router]);

  if (!ready || !user || user.role !== "admin") {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Spinner />
      </div>
    );
  }

  return (
    <AppShell nav={adminNav} user={user} onLogout={logout}>
      {children}
    </AppShell>
  );
}
