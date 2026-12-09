"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";
import { LayoutDashboard, UserRound } from "lucide-react";
import { useAuth } from "@/lib/auth";
import { AppShell, type NavItem } from "@/components/AppShell";
import { Spinner } from "@/components/ui/Spinner";

export default function ProfileLayout({ children }: { children: React.ReactNode }) {
  const { user, ready, logout } = useAuth();
  const router = useRouter();

  useEffect(() => {
    if (ready && !user) router.replace("/login");
  }, [ready, user, router]);

  if (!ready || !user) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Spinner />
      </div>
    );
  }

  const nav: NavItem[] = [
    {
      label: "Back to dashboard",
      href: user.role === "admin" ? "/admin" : "/client",
      icon: LayoutDashboard,
    },
    { label: "My profile", href: "/profile", icon: UserRound },
  ];

  return (
    <AppShell nav={nav} user={user} onLogout={logout}>
      {children}
    </AppShell>
  );
}
