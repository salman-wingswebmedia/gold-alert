"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { apiFetch, UserInfo } from "@/lib/api";
import { DashboardClient } from "@/components/DashboardClient";

export default function HomePage() {
  const router = useRouter();
  const [user, setUser] = useState<UserInfo | null>(null);
  const [clientIp, setClientIp] = useState("127.0.0.1");

  useEffect(() => {
    apiFetch<any>("/api/auth/me")
      .then((res) => {
        setUser(res.user);
        setClientIp(res.client_ip || "127.0.0.1");
      })
      .catch(() => {
        router.replace("/login");
      });
  }, [router]);

  if (!user) {
    return (
      <div className="min-h-screen flex items-center justify-center text-sm text-slate-400">
        Loading YourGold2Cash • The Gold Exchange...
      </div>
    );
  }

  return <DashboardClient initialUser={user} initialIp={clientIp} />;
}
