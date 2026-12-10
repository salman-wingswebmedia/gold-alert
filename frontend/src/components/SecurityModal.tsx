"use client";

import { FormEvent, useState } from "react";
import { X } from "lucide-react";
import { apiFetch, UserInfo } from "@/lib/api";

export function SecurityModal({
  user,
  clientIp,
  onClose,
  onUpdated,
  notify,
}: {
  user: UserInfo;
  clientIp: string;
  onClose: () => void;
  onUpdated: () => void;
  notify: (msg: string, err?: boolean) => void;
}) {
  const [setupData, setSetupData] = useState<{ secret: string; qr_svg: string } | null>(null);
  const [totpCode, setTotpCode] = useState("");
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null);
  const [disablePass, setDisablePass] = useState("");
  const [currPass, setCurrPass] = useState("");
  const [newPass, setNewPass] = useState("");

  async function generateQr() {
    try {
      const res = await apiFetch<any>("/api/auth/mfa/setup", { method: "POST" });
      setSetupData({ secret: res.secret, qr_svg: res.qr_svg });
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function confirmMfa(e: FormEvent) {
    e.preventDefault();
    try {
      const res = await apiFetch<any>("/api/auth/mfa/confirm", {
        method: "POST",
        body: JSON.stringify({ code: totpCode }),
      });
      setRecoveryCodes(res.recovery_codes);
      notify("TOTP MFA activated.");
      onUpdated();
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function disableMfa(e: FormEvent) {
    e.preventDefault();
    try {
      await apiFetch("/api/auth/mfa/disable", {
        method: "POST",
        body: JSON.stringify({ password: disablePass }),
      });
      notify("MFA disabled.");
      onUpdated();
      onClose();
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function updatePassword(e: FormEvent) {
    e.preventDefault();
    try {
      await apiFetch("/api/auth/password", {
        method: "POST",
        body: JSON.stringify({ current_password: currPass, new_password: newPass }),
      });
      notify("Password updated.");
      onClose();
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  return (
    <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4" onClick={onClose}>
      <div className="w-full max-w-2xl max-h-[90vh] overflow-y-auto rounded-2xl border border-[var(--border)] bg-[var(--bg-card)] shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between px-5 py-4 border-b border-[var(--border)]">
          <h3 className="font-semibold text-base">Account Security &amp; Two-Factor MFA</h3>
          <button onClick={onClose} className="p-1 rounded-lg border border-[var(--border)] hover:bg-white/5"><X className="w-4 h-4" /></button>
        </div>

        <div className="p-5 space-y-4">
          <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-4 flex items-center justify-between flex-wrap gap-2">
            <div>
              <div className="font-semibold text-sm">{user.name} ({user.email})</div>
              <div className="text-xs text-slate-400">Current IP: {clientIp} • Role: {user.role.toUpperCase()}</div>
            </div>
            <span className={`px-2.5 py-1 rounded-full text-xs font-semibold ${user.mfa_enabled ? "bg-green-500/15 text-green-400" : "bg-amber-500/15 text-amber-400"}`}>
              {user.mfa_enabled ? "MFA ENABLED" : "MFA NOT ENABLED"}
            </span>
          </div>

          <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-4 space-y-3">
            <div className="font-semibold text-sm">Authenticator App (TOTP 2FA)</div>
            {recoveryCodes ? (
              <div className="space-y-3">
                <div className="rounded-lg border border-green-500/30 bg-green-500/10 p-3 text-xs text-green-300">
                  <strong>MFA Activated!</strong> Store these 8 one-time recovery codes safely:
                </div>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                  {recoveryCodes.map((c) => (
                    <code key={c} className="rounded-lg border border-[var(--border)] bg-black/20 px-2 py-1.5 text-center text-xs">{c}</code>
                  ))}
                </div>
              </div>
            ) : user.mfa_enabled ? (
              <form onSubmit={disableMfa} className="flex flex-wrap gap-2 items-center">
                <input
                  type="password"
                  required
                  value={disablePass}
                  onChange={(e) => setDisablePass(e.target.value)}
                  placeholder="Current password to disable MFA"
                  className="rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-3 py-1.5 text-xs w-64"
                />
                <button type="submit" className="rounded-lg bg-red-500/15 border border-red-500/40 text-red-400 px-3 py-1.5 text-xs font-semibold">
                  Disable MFA
                </button>
              </form>
            ) : (
              <div className="space-y-3">
                <p className="text-xs text-slate-400">Scan a locally generated QR code with Google Authenticator, Authy, or 1Password.</p>
                {!setupData ? (
                  <button type="button" onClick={generateQr} className="rounded-lg bg-gradient-to-r from-yellow-400 to-amber-600 text-slate-950 px-3.5 py-2 text-xs font-semibold">
                    Generate Authenticator QR Code
                  </button>
                ) : (
                  <div className="flex flex-wrap gap-4 items-start pt-2">
                    <div className="bg-white p-3 rounded-xl" dangerouslySetInnerHTML={{ __html: setupData.qr_svg }} />
                    <div className="flex-1 min-w-[220px] space-y-2.5">
                      <div className="text-xs text-slate-400">Manual Setup Secret (Base32):</div>
                      <code className="block text-xs break-all bg-black/20 p-2 rounded-lg border border-[var(--border)]">{setupData.secret}</code>
                      <form onSubmit={confirmMfa} className="space-y-2">
                        <input
                          required
                          value={totpCode}
                          onChange={(e) => setTotpCode(e.target.value)}
                          placeholder="Enter 6-digit code"
                          className="w-44 rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-3 py-1.5 text-center font-mono text-sm tracking-widest"
                        />
                        <div>
                          <button type="submit" className="rounded-lg bg-gradient-to-r from-yellow-400 to-amber-600 text-slate-950 px-3.5 py-2 text-xs font-semibold">
                            Verify &amp; Activate MFA
                          </button>
                        </div>
                      </form>
                    </div>
                  </div>
                )}
              </div>
            )}
          </div>

          <form onSubmit={updatePassword} className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-4 space-y-3">
            <div className="font-semibold text-sm">Change Password</div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <input type="password" required value={currPass} onChange={(e) => setCurrPass(e.target.value)} placeholder="Current password" className="rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-3 py-2 text-xs" />
              <input type="password" required minLength={8} value={newPass} onChange={(e) => setNewPass(e.target.value)} placeholder="New password (8+ chars)" className="rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-3 py-2 text-xs" />
            </div>
            <button type="submit" className="rounded-lg border border-yellow-500/60 text-yellow-400 px-3.5 py-1.5 text-xs font-semibold">
              Update Password
            </button>
          </form>
        </div>
      </div>
    </div>
  );
}
