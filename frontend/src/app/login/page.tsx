"use client";

import { FormEvent, useState } from "react";
import { useRouter } from "next/navigation";
import { ShieldCheck, KeyRound } from "lucide-react";
import { apiFetch } from "@/lib/api";

export default function LoginPage() {
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [mfaToken, setMfaToken] = useState<string | null>(null);
  const [mfaCode, setMfaCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  async function handleLogin(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setLoading(true);
    try {
      const res = await apiFetch<any>("/api/auth/login", {
        method: "POST",
        body: JSON.stringify({ email, password }),
      });
      if (res.mfa_required) {
        setMfaToken(res.mfa_token);
      } else {
        router.push("/");
        router.refresh();
      }
    } catch (err: any) {
      setError(err.message || "Sign in failed.");
    } finally {
      setLoading(false);
    }
  }

  async function handleMfa(e: FormEvent) {
    e.preventDefault();
    if (!mfaToken) return;
    setError(null);
    setLoading(true);
    try {
      await apiFetch("/api/auth/mfa", {
        method: "POST",
        body: JSON.stringify({ mfa_token: mfaToken, code: mfaCode }),
      });
      router.push("/");
      router.refresh();
    } catch (err: any) {
      setError(err.message || "MFA verification failed.");
    } finally {
      setLoading(false);
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center p-6 bg-[radial-gradient(circle_at_top_right,rgba(231,180,82,0.16),transparent_48%)]">
      <div className="w-full max-w-md space-y-5">
        <div className="flex flex-col gap-2">
          <div className="inline-flex items-center justify-between gap-3 rounded-xl border border-[#C9A227]/35 bg-[#0B0804] px-4 py-2.5 shadow-lg">
            <img src="/brand/logo.png" alt="YourGold2Cash — The Gold Exchange" className="h-10 w-auto object-contain" />
            <a
              href="https://codeenvironment.xyz/gold2cash/"
              target="_blank"
              rel="noopener noreferrer"
              className="text-[11px] font-semibold text-[#E7B452] hover:underline shrink-0"
            >
              Website &rarr;
            </a>
          </div>
          <div className="px-1">
            <h1 className="font-display text-xl font-bold tracking-tight">The Gold Exchange • Valuation &amp; Arbitrage</h1>
            <p className="text-xs text-slate-400">YourGold2Cash live precious metals &amp; scrap gold desk</p>
          </div>
        </div>

        <div className="rounded-2xl border border-[var(--border)] bg-[var(--bg-card)] p-6 shadow-2xl">
          {!mfaToken ? (
            <form onSubmit={handleLogin} className="space-y-4">
              <div>
                <h2 className="text-lg font-semibold flex items-center gap-2">
                  <ShieldCheck className="w-5 h-5 text-[#E7B452]" /> Staff Portal Sign In
                </h2>
                <p className="text-xs text-slate-400 mt-0.5">Role-based access • TOTP MFA ready • PostgreSQL &amp; Redis Celery</p>
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 mb-1">Work Email</label>
                <input
                  type="email"
                  required
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  placeholder="admin@wingmedia.local"
                  className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2 text-sm focus:border-[#E7B452] focus:outline-none"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 mb-1">Password</label>
                <input
                  type="password"
                  required
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  placeholder="••••••••••••"
                  className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2 text-sm focus:border-[#E7B452] focus:outline-none"
                />
              </div>

              {error && (
                <div className="rounded-lg border border-red-500/40 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                  {error}
                </div>
              )}

              <button
                type="submit"
                disabled={loading}
                className="w-full rounded-lg btn-gold font-semibold py-2.5 text-sm disabled:opacity-50"
              >
                {loading ? "Signing in..." : "Sign In"}
              </button>

              <div className="pt-4 border-t border-dashed border-[var(--border)] space-y-2">
                <div className="text-xs font-semibold text-slate-400">Local Demo Accounts</div>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    onClick={() => { setEmail("admin@wingmedia.local"); setPassword("WingAdmin!2026"); }}
                    className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs hover:border-[#E7B452]"
                  >
                    Admin: <code>admin@wingmedia.local</code>
                  </button>
                  <button
                    type="button"
                    onClick={() => { setEmail("staff@wingmedia.local"); setPassword("WingStaff!2026"); }}
                    className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs hover:border-[#E7B452]"
                  >
                    Staff: <code>staff@wingmedia.local</code>
                  </button>
                </div>
                <p className="text-[11px] text-slate-400">Click either chip to autofill local demo credentials.</p>
              </div>
            </form>
          ) : (
            <form onSubmit={handleMfa} className="space-y-4">
              <div>
                <h2 className="text-lg font-semibold flex items-center gap-2">
                  <KeyRound className="w-5 h-5 text-[#E7B452]" /> Two-Factor Verification
                </h2>
                <p className="text-xs text-slate-400 mt-0.5">Enter the 6-digit code from your Authenticator app or an 8-char backup recovery code.</p>
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 mb-1">Authenticator / Recovery Code</label>
                <input
                  type="text"
                  required
                  value={mfaCode}
                  onChange={(e) => setMfaCode(e.target.value)}
                  placeholder="123456 or ABCD-1234"
                  className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2 text-center font-mono text-base tracking-widest focus:border-[#E7B452] focus:outline-none"
                />
              </div>

              {error && (
                <div className="rounded-lg border border-red-500/40 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                  {error}
                </div>
              )}

              <button
                type="submit"
                disabled={loading}
                className="w-full rounded-lg btn-gold font-semibold py-2.5 text-sm"
              >
                {loading ? "Verifying..." : "Verify & Enter Dashboard"}
              </button>
              <button
                type="button"
                onClick={() => { setMfaToken(null); setError(null); }}
                className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] py-2 text-xs font-medium"
              >
                Back to Password Sign In
              </button>
            </form>
          )}
        </div>

        <p className="text-center text-[11px] text-slate-400">
          © 2026 YourGold2Cash • The Gold Exchange. Decision-support estimates only; physical testing required.
        </p>
      </div>
    </div>
  );
}
