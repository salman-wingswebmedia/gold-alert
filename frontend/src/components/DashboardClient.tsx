"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  Activity, Bell, Bot, Coins, Database, ExternalLink, LogOut, Menu,
  RefreshCw, Scale, Search, Settings, Shield, Upload, Users, X,
} from "lucide-react";
import { apiFetch, Deal, formatGbp, formatNum, MetalRate, UserInfo } from "@/lib/api";
import { SpotChart } from "./SpotChart";
import { DealModal } from "./DealModal";
import { SecurityModal } from "./SecurityModal";

type ViewKey = "overview" | "deals" | "pricing" | "review" | "refiners" | "sources" | "alerts" | "users";

export function DashboardClient({ initialUser, initialIp }: { initialUser: UserInfo; initialIp: string }) {
  const router = useRouter();
  const [user, setUser] = useState<UserInfo>(initialUser);
  const [view, setView] = useState<ViewKey>("overview");
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [lightMode, setLightMode] = useState(false);
  const [toasts, setToasts] = useState<{ id: number; msg: string; err: boolean }[]>([]);
  const [health, setHealth] = useState<{ postgresql: boolean; redis: boolean }>({ postgresql: true, redis: true });

  const [overview, setOverview] = useState<any>(null);
  const [deals, setDeals] = useState<Deal[]>([]);
  const [dealFilters, setDealFilters] = useState({ q: "", source_id: "", carat: "", confidence: "", min_profit: "", hide_plated: false, sort: "profit_desc" });
  const [dealsPage, setDealsPage] = useState(1);
  const [dealsPageSize, setDealsPageSize] = useState(25);
  const [dealsPagination, setDealsPagination] = useState({ page: 1, page_size: 25, total: 0, total_pages: 1, has_prev: false, has_next: false });
  const [pricingData, setPricingData] = useState<any>(null);
  const [pricingHours, setPricingHours] = useState(168);
  const [reviewTab, setReviewTab] = useState("manual_review");
  const [reviewPage, setReviewPage] = useState(1);
  const [reviewPageSize, setReviewPageSize] = useState(25);
  const [reviewPagination, setReviewPagination] = useState({ page: 1, page_size: 25, total: 0, total_pages: 1, has_prev: false, has_next: false });
  const [refinerData, setRefinerData] = useState<any>(null);
  const [sourcesData, setSourcesData] = useState<any>(null);
  const [alertsData, setAlertsData] = useState<any>(null);
  const [usersData, setUsersData] = useState<any>(null);

  const [inspectDealId, setInspectDealId] = useState<number | null>(null);
  const [showSecurityModal, setShowSecurityModal] = useState(false);
  const [showFeedModal, setShowFeedModal] = useState(false);
  const [showNewUserModal, setShowNewUserModal] = useState(false);
  const [editUserObj, setEditUserObj] = useState<any>(null);

  // Quick calculator state
  const [qc, setQc] = useState({ carat: "18ct", gross: "20", stone: "0", ask: "800", curr: "GBP", prem: "0", ship: "0", test: "0" });
  const [qcRes, setQcRes] = useState<any>(null);

  // Refiner form state
  const [thForm, setThForm] = useState({ min_profit_gbp: 50, min_margin_pct: 20, default_refiner_payout_pct: 96.5, default_testing_fee_gbp: 0, alert_exclude_manual_review: true });
  const [rulesEdit, setRulesEdit] = useState<any[]>([]);
  const [defaultRefinerId, setDefaultRefinerId] = useState<number>(1);

  // Partner feed modal state
  const [feedForm, setFeedForm] = useState({ source_id: "", format: "csv", content: "" });

  // Integrations form state
  const [intForm, setIntForm] = useState<Record<string, any>>({});

  // Users modal state
  const [newUser, setNewUser] = useState({ name: "", email: "", password: "", role: "staff", allowed_ips: "" });
  const [editUserForm, setEditUserForm] = useState({ role: "staff", is_active: true, allowed_ips: "", new_password: "", reset_mfa: false });

  const isAdmin = user.role === "admin";

  const notify = useCallback((msg: string, err = false) => {
    const id = Date.now() + Math.random();
    setToasts((prev) => [...prev, { id, msg, err }]);
    setTimeout(() => setToasts((prev) => prev.filter((t) => t.id !== id)), 4200);
  }, []);

  const refreshMe = useCallback(async () => {
    try {
      const me = await apiFetch<any>("/api/auth/me");
      setUser(me.user);
    } catch {
      router.push("/login");
    }
  }, [router]);

  const loadHealth = useCallback(async () => {
    try {
      const h = await apiFetch<any>("/api/health");
      setHealth({ postgresql: !!h.postgresql, redis: !!h.redis });
    } catch {}
  }, []);

  const loadView = useCallback(async (v: ViewKey = view) => {
    try {
      if (v === "overview") {
        const res = await apiFetch<any>("/api/dashboard/overview");
        setOverview(res);
      } else if (v === "deals") {
        const usp = new URLSearchParams();
        if (dealFilters.q) usp.set("q", dealFilters.q);
        if (dealFilters.source_id) usp.set("source_id", dealFilters.source_id);
        if (dealFilters.carat) usp.set("carat", dealFilters.carat);
        if (dealFilters.confidence) usp.set("confidence", dealFilters.confidence);
        if (dealFilters.min_profit) usp.set("min_profit", dealFilters.min_profit);
        if (dealFilters.hide_plated) usp.set("hide_plated", "true");
        usp.set("sort", dealFilters.sort);
        usp.set("page", String(dealsPage));
        usp.set("page_size", String(dealsPageSize));
        const [dRes, sRes] = await Promise.all([apiFetch<any>(`/api/deals?${usp}`), apiFetch<any>("/api/sources")]);
        setDeals(dRes.deals);
        if (dRes.pagination) setDealsPagination(dRes.pagination);
        setSourcesData(sRes);
      } else if (v === "pricing") {
        const res = await apiFetch<any>(`/api/pricing?hours=${pricingHours}`);
        setPricingData(res);
      } else if (v === "review") {
        const usp = new URLSearchParams();
        if (reviewTab === "manual_review") usp.set("confidence", "manual_review");
        else usp.set("workflow", reviewTab);
        usp.set("page", String(reviewPage));
        usp.set("page_size", String(reviewPageSize));
        const res = await apiFetch<any>(`/api/deals?${usp}`);
        setDeals(res.deals);
        if (res.pagination) setReviewPagination(res.pagination);
      } else if (v === "refiners") {
        const res = await apiFetch<any>("/api/refiners");
        setRefinerData(res);
        setThForm(res.thresholds);
        setRulesEdit(res.rules);
        const def = res.refiners.find((r: any) => r.is_default);
        if (def) setDefaultRefinerId(def.id);
      } else if (v === "sources") {
        const res = await apiFetch<any>("/api/sources");
        setSourcesData(res);
      } else if (v === "alerts") {
        const res = await apiFetch<any>("/api/alerts");
        setAlertsData(res);
        const s = res.settings || {};
        setIntForm({
          metals_provider: s.metals_provider?.value || "simulator",
          pricing_refresh_seconds: String(s.pricing_refresh_seconds?.value || 300),
          metalpriceapi_key: "",
          goldapi_key: "",
          exchangerate_api_key: "",
          ebay_environment: s.ebay_environment?.value || "sandbox",
          ebay_client_id: "",
          ebay_client_secret: "",
          telegram_bot_token: "",
          telegram_chat_id: s.telegram_chat_id?.value || "",
          openai_enrichment_enabled: s.openai_enrichment_enabled?.value ? "1" : "0",
          openai_api_key: "",
          _placeholders: {
            metalpriceapi_key: s.metalpriceapi_key?.value || "",
            goldapi_key: s.goldapi_key?.value || "",
            exchangerate_api_key: s.exchangerate_api_key?.value || "",
            ebay_client_id: s.ebay_client_id?.value || "",
            ebay_client_secret: s.ebay_client_secret?.value || "",
            telegram_bot_token: s.telegram_bot_token?.value || "",
            openai_api_key: s.openai_api_key?.value || "",
          },
        });
      } else if (v === "users") {
        const res = await apiFetch<any>("/api/users");
        setUsersData(res);
      }
    } catch (e: any) {
      notify(e.message, true);
    }
  }, [view, dealFilters, dealsPage, dealsPageSize, pricingHours, reviewTab, reviewPage, reviewPageSize, notify]);

  const runQuickCalc = useCallback(async (e?: FormEvent) => {
    if (e) e.preventDefault();
    try {
      const r = await apiFetch<any>("/api/pricing/simulate-calc", {
        method: "POST",
        body: JSON.stringify({
          stated_carat: qc.carat,
          gross_weight_g: Number(qc.gross || 0),
          stone_deduction_g: Number(qc.stone || 0),
          ask_price: Number(qc.ask || 0),
          currency: qc.curr,
          buyer_premium_pct: Number(qc.prem || 0),
          shipping: Number(qc.ship || 0),
          testing_cost_gbp: Number(qc.test || 0),
        }),
      });
      setQcRes(r.result);
    } catch (err: any) {
      notify(err.message, true);
    }
  }, [qc, notify]);

  useEffect(() => {
    loadHealth();
    loadView(view);
  }, [view, loadHealth, loadView]);

  useEffect(() => {
    if (view === "overview" || view === "pricing") runQuickCalc();
  }, [view, runQuickCalc]);

  useEffect(() => {
    document.documentElement.classList.toggle("light", lightMode);
  }, [lightMode]);

  async function handleRefreshSpot() {
    try {
      const r = await apiFetch<any>("/api/pricing/refresh", { method: "POST", body: JSON.stringify({ recalculate: true }) });
      if (r.rate.status === "fallback" || r.rate.error_message) {
        notify(`${r.rate.provider}: ${r.rate.error_message || "Using fallback rates."}`, true);
      } else {
        notify(`Rates refreshed (${r.rate.provider}). Recalculated ${r.recalculated_deals} deals.`);
      }
      loadView(view);
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function handlePollAll(useCelery = true) {
    try {
      const r = await apiFetch<any>("/api/sources/poll", {
        method: "POST",
        body: JSON.stringify({ use_async_celery: useCelery }),
      });
      if (r.queued) {
        notify(`Celery background poll queued (task ${r.celery_task_id.slice(0, 8)}...).`);
        setTimeout(() => loadView(view), 2200);
      } else {
        notify("Poll cycle completed across enabled sources.");
        loadView(view);
      }
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function handlePlaywrightDemo() {
    try {
      const r = await apiFetch<any>("/api/sources/playwright-run", {
        method: "POST",
        body: JSON.stringify({ run_demo_catalog: true }),
      });
      notify(`Playwright Chromium extracted ${r.stats.fetched} lots (${r.stats.created} new, ${r.stats.alerts} alerts).`);
      loadView(view);
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function handleLogout() {
    await apiFetch("/api/auth/logout", { method: "POST" });
    router.push("/login");
  }

  const rate: MetalRate | null = overview?.rate || pricingData?.latest || null;

  const navItems: { key: ViewKey; label: string; icon: any; adminOnly?: boolean }[] = [
    { key: "overview", label: "Overview Desk", icon: Activity },
    { key: "deals", label: "Live Arbitrage Deals", icon: Coins },
    { key: "pricing", label: "Metals & FX Engine", icon: Scale },
    { key: "review", label: "Watchlist & Review", icon: Search },
    { key: "refiners", label: "Refiners & Thresholds", icon: Settings },
    { key: "sources", label: "Sources, Playwright & Celery", icon: Bot },
    { key: "alerts", label: "Alerts & API Vault", icon: Bell },
    { key: "users", label: "Users, MFA & Audit", icon: Users, adminOnly: true },
  ];

  function renderPagination(
    meta: { page: number; page_size: number; total: number; total_pages: number; has_prev: boolean; has_next: boolean },
    pageSize: number,
    onPageChange: (p: number) => void,
    onPageSizeChange: (sz: number) => void,
  ) {
    const start = meta.total === 0 ? 0 : (meta.page - 1) * meta.page_size + 1;
    const end = Math.min(meta.total, meta.page * meta.page_size);
    const pages: (number | "...")[] = [];
    for (let i = 1; i <= meta.total_pages; i++) {
      if (i === 1 || i === meta.total_pages || Math.abs(i - meta.page) <= 1) {
        pages.push(i);
      } else if (pages[pages.length - 1] !== "...") {
        pages.push("...");
      }
    }

    return (
      <div className="flex flex-wrap items-center justify-between gap-3 pt-4 mt-3 border-t border-[var(--border)] text-xs">
        <div className="flex items-center gap-3 text-slate-400">
          <span>
            Showing <strong className="text-[var(--text)]">{start}–{end}</strong> of <strong className="text-[var(--text)]">{meta.total}</strong>
          </span>
          <label className="inline-flex items-center gap-1.5">
            <span>Rows:</span>
            <select
              value={pageSize}
              onChange={(e) => onPageSizeChange(Number(e.target.value))}
              className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2 py-1 text-xs text-[var(--text)]"
            >
              {[15, 25, 50, 100].map((n) => (
                <option key={n} value={n}>{n}</option>
              ))}
            </select>
          </label>
        </div>

        <div className="flex items-center gap-1">
          <button
            type="button"
            disabled={!meta.has_prev}
            onClick={() => onPageChange(meta.page - 1)}
            className="rounded-lg border border-[var(--border)] px-2.5 py-1 text-xs font-medium disabled:opacity-40 disabled:cursor-not-allowed hover:border-[#E7B452]"
          >
            Prev
          </button>
          {pages.map((p, idx) =>
            p === "..." ? (
              <span key={`e-${idx}`} className="px-1.5 text-slate-400">...</span>
            ) : (
              <button
                key={p}
                type="button"
                onClick={() => onPageChange(p)}
                className={`min-w-[28px] rounded-lg px-2 py-1 text-xs font-semibold ${
                  p === meta.page ? "btn-gold" : "border border-[var(--border)] hover:border-[#E7B452]"
                }`}
              >
                {p}
              </button>
            ),
          )}
          <button
            type="button"
            disabled={!meta.has_next}
            onClick={() => onPageChange(meta.page + 1)}
            className="rounded-lg border border-[var(--border)] px-2.5 py-1 text-xs font-medium disabled:opacity-40 disabled:cursor-not-allowed hover:border-[#E7B452]"
          >
            Next
          </button>
        </div>
      </div>
    );
  }

  function renderDealsTable(list: Deal[], compact = false) {
    if (!list.length) return <div className="py-8 text-sm text-slate-400">No matching listings found.</div>;
    return (
      <div className="overflow-x-auto">
        <table className="w-full text-xs">
          <thead>
            <tr className="border-b border-[var(--border)] text-left text-[11px] uppercase tracking-wider text-slate-400">
              <th className="py-2.5 px-2">Item</th>
              <th className="py-2.5 px-2">Source</th>
              <th className="py-2.5 px-2 text-right">Ask / Cost</th>
              <th className="py-2.5 px-2">Weight &amp; Purity</th>
              <th className="py-2.5 px-2 text-right">Melt / Payout</th>
              <th className="py-2.5 px-2 text-right">Est. Profit</th>
              <th className="py-2.5 px-2">Confidence</th>
              {!compact && <th className="py-2.5 px-2">Status</th>}
              <th className="py-2.5 px-2 text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {list.map((d) => {
              const p = d.estimated_profit_gbp;
              const pCls = p === null ? "text-slate-400" : p >= 50 ? "text-green-400" : p > 0 ? "text-[var(--accent)]" : "text-red-400";
              return (
                <tr key={d.id} className="border-b border-[var(--border)] hover:bg-[#E7B452]/[0.04]">
                  <td className="py-2.5 px-2 min-w-[240px]">
                    <div className="flex items-center gap-2.5">
                      <img src={d.image_url || "/icons/gold-scrap.svg"} alt="" className="w-11 h-11 rounded-lg border border-[var(--border)] bg-[#0B0804] object-cover shrink-0" />
                      <div>
                        <div className="font-semibold text-[13px] leading-snug">{d.title}</div>
                        <div className="text-[11px] text-slate-400 flex flex-wrap gap-2">
                          {d.seller_or_house && <span>{d.seller_or_house}</span>}
                          {d.listing_url && (
                            <a href={d.listing_url} target="_blank" rel="noopener noreferrer" className="text-[var(--accent)] inline-flex items-center gap-0.5 hover:underline">
                              Listing <ExternalLink className="w-3 h-3" />
                            </a>
                          )}
                        </div>
                      </div>
                    </div>
                  </td>
                  <td className="py-2.5 px-2">
                    <div className="font-medium">{d.source_name}</div>
                    <div className="text-[11px] text-slate-400">{d.external_listing_id}</div>
                  </td>
                  <td className="py-2.5 px-2 text-right">
                    <div className="font-semibold">{formatGbp(d.ask_price_gbp)}</div>
                    {d.native_currency !== "GBP" && <div className="text-[11px] text-slate-400">{d.native_currency} {formatNum(d.ask_price_native, 2)}</div>}
                    <div className="text-[11px] text-slate-400">Total: {formatGbp(d.total_cost_gbp)}</div>
                  </td>
                  <td className="py-2.5 px-2">
                    <div className="font-semibold">{d.stated_carat || "Unknown"} {d.fineness_mark ? `(${d.fineness_mark})` : ""}</div>
                    <div className="text-[11px] text-slate-400">Net: {d.net_gold_weight_g !== null ? `${formatNum(d.net_gold_weight_g, 2)}g` : "Missing"}</div>
                  </td>
                  <td className="py-2.5 px-2 text-right">
                    <div>{formatGbp(d.melt_value_gbp)}</div>
                    <div className="text-[11px] text-slate-400">Pay ({formatNum(d.refiner_payout_pct, 1)}%): {formatGbp(d.estimated_payout_gbp)}</div>
                  </td>
                  <td className="py-2.5 px-2 text-right">
                    <div className={`font-bold text-sm ${pCls}`}>{formatGbp(d.estimated_profit_gbp)}</div>
                    <div className="text-[11px] text-slate-400">{d.margin_pct !== null ? `${formatNum(d.margin_pct, 1)}% margin` : "—"}</div>
                  </td>
                  <td className="py-2.5 px-2">
                    <div className="flex flex-col gap-1 items-start">
                      <span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                        d.confidence_status === "explicit" ? "bg-green-500/15 text-green-400"
                        : d.confidence_status === "parsed" ? "bg-sky-500/15 text-sky-400"
                        : "bg-amber-500/15 text-amber-400"
                      }`}>
                        {d.confidence_status.toUpperCase()} ({d.confidence_score}%)
                      </span>
                      {d.is_plated_suspect && <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-red-500/20 text-red-400">PLATED RISK</span>}
                      {d.has_non_gold_components && <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-amber-500/20 text-amber-300">STONES/MECH</span>}
                    </div>
                  </td>
                  {!compact && <td className="py-2.5 px-2"><span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-500/20">{d.workflow_status}</span></td>}
                  <td className="py-2.5 px-2 text-right">
                    <button onClick={() => setInspectDealId(d.id)} className="rounded-lg btn-gold-outline px-2.5 py-1 text-[11px] font-semibold">
                      Inspect
                    </button>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    );
  }

  return (
    <div className="flex min-h-screen">
      {/* Sidebar */}
      <aside className={`fixed md:sticky top-0 left-0 z-40 h-screen w-64 border-r border-[var(--border)] bg-[var(--bg-elev)] flex flex-col transition-transform ${sidebarOpen ? "translate-x-0" : "-translate-x-full md:translate-x-0"}`}>
        <div className="p-4 border-b border-[var(--border)] flex items-center justify-between gap-2">
          <div className="min-w-0 flex-1 space-y-1.5">
            <div className="rounded-lg border border-[#C9A227]/35 bg-[#0B0804] px-2.5 py-1.5">
              <img src="/brand/logo.png" alt="YourGold2Cash" className="h-8 w-auto object-contain" />
            </div>
            <div className="flex items-center justify-between text-[11px] px-0.5">
              <span className="font-display font-bold text-[var(--accent)]">The Gold Exchange</span>
              <a href="https://codeenvironment.xyz/gold2cash/" target="_blank" rel="noopener noreferrer" className="text-slate-400 hover:text-[var(--accent)] underline">Site</a>
            </div>
          </div>
          <button onClick={() => setSidebarOpen(false)} className="md:hidden p-1"><X className="w-4 h-4" /></button>
        </div>

        <nav className="p-2.5 flex-1 overflow-y-auto space-y-1">
          {navItems.filter((n) => !n.adminOnly || isAdmin).map((item) => {
            const Icon = item.icon;
            const active = view === item.key;
            return (
              <button
                key={item.key}
                onClick={() => { setView(item.key); setSidebarOpen(false); }}
                className={`w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-[13px] font-medium text-left transition ${
                  active ? "bg-[#E7B452]/15 text-[var(--accent)] font-semibold border border-[#C9A227]/25" : "text-slate-400 hover:bg-[#E7B452]/5 hover:text-[var(--text)]"
                }`}
              >
                <Icon className="w-4 h-4 shrink-0" />
                <span>{item.label}</span>
              </button>
            );
          })}
        </nav>

        <div className="p-3 border-t border-[var(--border)] space-y-2.5">
          <div className="flex items-center justify-between text-[11px] px-1">
            <span className="inline-flex items-center gap-1 text-slate-400">
              <Database className="w-3 h-3" /> PG17: <strong className={health.postgresql ? "text-green-400" : "text-red-400"}>{health.postgresql ? "ON" : "OFF"}</strong>
            </span>
            <span className="text-slate-400">
              Redis: <strong className={health.redis ? "text-green-400" : "text-amber-400"}>{health.redis ? "ON" : "OFF"}</strong>
            </span>
          </div>

          <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-3 space-y-2">
            <div className="font-semibold text-xs truncate">{user.name}</div>
            <div className="flex gap-1.5">
              <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-[#E7B452]/15 text-[var(--accent)]">{user.role.toUpperCase()}</span>
              <span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${user.mfa_enabled ? "bg-green-500/15 text-green-400" : "bg-amber-500/15 text-amber-400"}`}>
                {user.mfa_enabled ? "MFA ON" : "MFA OFF"}
              </span>
            </div>
            <div className="flex gap-1.5 pt-1">
              <button onClick={() => setShowSecurityModal(true)} className="flex-1 rounded-lg border border-[var(--border)] px-2 py-1 text-[11px] hover:bg-[#E7B452]/5 inline-flex items-center justify-center gap-1">
                <Shield className="w-3 h-3" /> 2FA
              </button>
              <button onClick={handleLogout} className="flex-1 rounded-lg border border-[var(--border)] px-2 py-1 text-[11px] hover:bg-[#E7B452]/5 inline-flex items-center justify-center gap-1">
                <LogOut className="w-3 h-3" /> Out
              </button>
            </div>
          </div>
          <div className="text-center text-[10px] text-slate-400">© 2026 YourGold2Cash</div>
        </div>
      </aside>

      {/* Main Content */}
      <div className="flex-1 min-w-0 flex flex-col">
        <header className="sticky top-0 z-30 border-b border-[var(--border)] bg-[var(--bg-elev)] px-5 py-3 flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <button onClick={() => setSidebarOpen(true)} className="md:hidden p-1.5 rounded-lg border border-[var(--border)]"><Menu className="w-4 h-4" /></button>
            <div>
              <h2 className="font-display font-bold text-lg tracking-wide">{navItems.find((n) => n.key === view)?.label}</h2>
              {rate && (
                <div className="text-xs text-slate-400 flex flex-wrap gap-3 mt-0.5">
                  <span>XAU: <strong className="text-[var(--accent)]">{formatGbp(rate.xau_gbp_g)}/g</strong> ({formatGbp(rate.xau_gbp_oz)}/oz)</span>
                  <span>XAG: <strong>{formatGbp(rate.xag_gbp_g)}/g</strong></span>
                  <span>GBP/USD: <strong>{formatNum(rate.gbp_usd, 4)}</strong></span>
                  <span>GBP/EUR: <strong>{formatNum(rate.gbp_eur, 4)}</strong></span>
                  <span className={`px-2 py-0.2 rounded-full text-[10px] font-semibold ${rate.is_simulated ? "bg-amber-500/15 text-amber-400" : "bg-green-500/15 text-green-400"}`}>{rate.provider} ({rate.rate_age_label})</span>
                </div>
              )}
            </div>
          </div>

          <div className="flex flex-wrap gap-2">
            <button onClick={() => setLightMode(!lightMode)} className="rounded-lg border border-[var(--border)] px-3 py-1.5 text-xs font-medium hover:bg-[#E7B452]/5">Theme</button>
            <button onClick={handleRefreshSpot} className="rounded-lg btn-gold-outline px-3 py-1.5 text-xs font-semibold inline-flex items-center gap-1.5">
              <RefreshCw className="w-3.5 h-3.5" /> Refresh Spot
            </button>
            <button onClick={() => handlePollAll(true)} className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold">
              Poll Sources (Celery)
            </button>
          </div>
        </header>

        <main className="p-5 max-w-[1520px] w-full mx-auto space-y-5">
          {view === "overview" && overview && (
            <>
              {overview.rate.error_message && (
                <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-300">
                  <strong>Pricing Provider Notice:</strong> {overview.rate.error_message}
                </div>
              )}

              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="text-[11px] uppercase tracking-wider text-slate-400">Gold (XAU) Spot</div>
                  <div className="text-2xl font-bold text-[var(--accent)] mt-1">{formatGbp(overview.rate.xau_gbp_g)} <span className="text-xs text-slate-400">/g</span></div>
                  <div className="text-xs text-slate-400 mt-1">{formatGbp(overview.rate.xau_gbp_oz)} / troy oz • {overview.rate.rate_age_label}</div>
                </div>
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="text-[11px] uppercase tracking-wider text-slate-400">Qualifying Opportunities</div>
                  <div className="text-2xl font-bold text-green-400 mt-1">{overview.kpis.qualifying_deals}</div>
                  <div className="text-xs text-slate-400 mt-1">Min £{overview.thresholds.min_profit_gbp} &amp; {overview.thresholds.min_margin_pct}% • Active: {overview.kpis.active_deals}</div>
                </div>
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="text-[11px] uppercase tracking-wider text-slate-400">Profit Pipeline</div>
                  <div className="text-2xl font-bold mt-1">{formatGbp(overview.kpis.pipeline_profit_gbp)}</div>
                  <div className="text-xs text-slate-400 mt-1">Manual Review Queue: <strong>{overview.kpis.manual_review_count}</strong></div>
                </div>
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="text-[11px] uppercase tracking-wider text-slate-400">FX &amp; Alerts Today</div>
                  <div className="text-2xl font-bold mt-1">{overview.kpis.alerts_today} <span className="text-xs text-slate-400">alerts</span></div>
                  <div className="text-xs text-slate-400 mt-1">GBP/USD {formatNum(overview.rate.gbp_usd, 4)} • GBP/EUR {formatNum(overview.rate.gbp_eur, 4)}</div>
                </div>
              </div>

              <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                {Object.values(overview.rate.carats as Record<string, any>).map((c) => (
                  <div key={c.label} className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-3">
                    <div className="text-[11px] text-slate-400 font-semibold">{c.label}</div>
                    <div className="text-lg font-bold mt-0.5">{formatGbp(c.per_g)}<span className="text-xs text-slate-400">/g</span></div>
                    <div className="text-[11px] text-slate-400">{formatGbp(c.per_oz)}/oz</div>
                  </div>
                ))}
              </div>

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="flex items-center justify-between mb-3">
                    <h3 className="font-semibold text-sm">XAU/GBP Spot Trend</h3>
                    <span className="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-[#E7B452]/15 text-[var(--accent)]">{overview.rate.provider}</span>
                  </div>
                  <SpotChart points={overview.history} />
                </div>

                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="flex items-center justify-between mb-3">
                    <h3 className="font-semibold text-sm">Quick Melt &amp; Profit Estimator</h3>
                    <span className="text-xs text-slate-400">24ct Spot: {formatGbp(overview.rate.carat_24_gbp_g)}/g</span>
                  </div>
                  <form onSubmit={runQuickCalc} className="space-y-3">
                    <div className="grid grid-cols-3 gap-2.5">
                      <div>
                        <label className="block text-[11px] text-slate-400 mb-1">Carat</label>
                        <select value={qc.carat} onChange={(e) => setQc({ ...qc, carat: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs">
                          {["9ct", "14ct", "18ct", "21ct", "22ct", "24ct"].map((c) => <option key={c} value={c}>{c}</option>)}
                        </select>
                      </div>
                      <div>
                        <label className="block text-[11px] text-slate-400 mb-1">Gross (g)</label>
                        <input type="number" step="0.01" value={qc.gross} onChange={(e) => setQc({ ...qc, gross: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs" />
                      </div>
                      <div>
                        <label className="block text-[11px] text-slate-400 mb-1">Stones (g)</label>
                        <input type="number" step="0.01" value={qc.stone} onChange={(e) => setQc({ ...qc, stone: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs" />
                      </div>
                      <div>
                        <label className="block text-[11px] text-slate-400 mb-1">Ask / Bid</label>
                        <input type="number" step="0.01" value={qc.ask} onChange={(e) => setQc({ ...qc, ask: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs" />
                      </div>
                      <div>
                        <label className="block text-[11px] text-slate-400 mb-1">Currency</label>
                        <select value={qc.curr} onChange={(e) => setQc({ ...qc, curr: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs">
                          <option value="GBP">GBP (£)</option><option value="USD">USD ($)</option><option value="EUR">EUR (€)</option>
                        </select>
                      </div>
                      <div>
                        <label className="block text-[11px] text-slate-400 mb-1">Premium %</label>
                        <input type="number" step="0.1" value={qc.prem} onChange={(e) => setQc({ ...qc, prem: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5 text-xs" />
                      </div>
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                      <button type="submit" className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold">Calculate</button>
                      {qcRes && (
                        <div className="text-xs">
                          Melt: <strong>{formatGbp(qcRes.melt_value_gbp)}</strong> • Payout: <strong>{formatGbp(qcRes.estimated_payout_gbp)}</strong> • Net:{" "}
                          <strong className={qcRes.estimated_profit_gbp >= 0 ? "text-green-400" : "text-red-400"}>
                            {formatGbp(qcRes.estimated_profit_gbp)} ({formatNum(qcRes.margin_pct, 1)}%)
                          </strong>
                        </div>
                      )}
                    </div>
                  </form>
                </div>
              </div>

              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                <div className="flex items-center justify-between mb-3">
                  <h3 className="font-semibold text-sm">Top Arbitrage Opportunities</h3>
                  <button onClick={() => setView("deals")} className="text-xs text-[var(--accent)] hover:underline">View All Deals &rarr;</button>
                </div>
                {renderDealsTable(overview.top_deals, true)}
              </div>
            </>
          )}

          {view === "deals" && (
            <>
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <input placeholder="Search title / description..." value={dealFilters.q} onChange={(e) => { setDealFilters({ ...dealFilters, q: e.target.value }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs" />
                <select value={dealFilters.source_id} onChange={(e) => { setDealFilters({ ...dealFilters, source_id: e.target.value }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs">
                  <option value="">All Sources</option>
                  {(sourcesData?.sources || []).map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}
                </select>
                <select value={dealFilters.carat} onChange={(e) => { setDealFilters({ ...dealFilters, carat: e.target.value }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs">
                  <option value="">All Carats</option>
                  {["9ct", "14ct", "18ct", "21ct", "22ct", "24ct"].map((c) => <option key={c} value={c}>{c}</option>)}
                </select>
                <select value={dealFilters.confidence} onChange={(e) => { setDealFilters({ ...dealFilters, confidence: e.target.value }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs">
                  <option value="">All Confidence Levels</option>
                  <option value="explicit">Explicit</option><option value="parsed">Parsed</option><option value="ai_inferred">AI Inferred</option><option value="manual_review">Manual Review</option>
                </select>
                <input type="number" placeholder="Min Profit (£)" value={dealFilters.min_profit} onChange={(e) => { setDealFilters({ ...dealFilters, min_profit: e.target.value }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs" />
                <select value={dealFilters.sort} onChange={(e) => { setDealFilters({ ...dealFilters, sort: e.target.value }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs">
                  <option value="profit_desc">Highest Est. Profit</option><option value="margin_desc">Highest Margin %</option><option value="newest">Newest First</option><option value="price_asc">Lowest Ask Price</option>
                </select>
                <label className="flex items-center gap-2 text-xs px-1">
                  <input type="checkbox" checked={dealFilters.hide_plated} onChange={(e) => { setDealFilters({ ...dealFilters, hide_plated: e.target.checked }); setDealsPage(1); }} />
                  Hide Plated Suspects
                </label>
                <div className="flex gap-2">
                  <button onClick={() => loadView("deals")} className="rounded-lg btn-gold px-3 py-1.5 text-xs font-semibold">Apply</button>
                  <button onClick={() => { setDealFilters({ q: "", source_id: "", carat: "", confidence: "", min_profit: "", hide_plated: false, sort: "profit_desc" }); setDealsPage(1); }} className="rounded-lg border border-[var(--border)] px-3 py-1.5 text-xs">Reset</button>
                </div>
              </div>
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                  <h3 className="font-semibold text-sm">Arbitrage Opportunities ({dealsPagination.total})</h3>
                  <span className="text-xs text-slate-400">Page {dealsPagination.page} of {dealsPagination.total_pages}</span>
                </div>
                {renderDealsTable(deals, false)}
                {renderPagination(dealsPagination, dealsPageSize, setDealsPage, (sz) => { setDealsPageSize(sz); setDealsPage(1); })}
              </div>
            </>
          )}

          {view === "pricing" && pricingData && (
            <>
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4 space-y-4">
                <div className="flex flex-wrap justify-between items-center gap-3">
                  <div>
                    <h3 className="font-semibold text-sm">Live Precious Metals &amp; FX Rates</h3>
                    <div className="text-xs text-slate-400">Provider: <strong>{pricingData.latest.provider}</strong> • Age: {pricingData.latest.rate_age_label} • Schedule: {pricingData.config.refresh_seconds}s</div>
                  </div>
                  <div className="flex gap-2">
                    <button onClick={async () => { try { const r = await apiFetch<any>("/api/pricing/recalculate", { method: "POST" }); notify(`Recalculated ${r.updated} deals.`); } catch (err: any) { notify(err.message, true); } }} className="rounded-lg border border-[var(--border)] px-3 py-1.5 text-xs">Recalculate Deals</button>
                    <button onClick={handleRefreshSpot} className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold">Fetch Latest Rates</button>
                  </div>
                </div>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th>Metal</th><th className="text-right py-2">GBP / Oz</th><th className="text-right py-2">GBP / Gram</th><th className="text-right py-2">USD / Oz</th><th className="text-right py-2">EUR / Oz</th></tr></thead>
                    <tbody>
                      <tr className="border-b border-[var(--border)]"><td className="py-2 font-semibold">Gold (XAU)</td><td className="text-right text-[var(--accent)] font-bold">{formatGbp(pricingData.latest.xau_gbp_oz)}</td><td className="text-right font-bold">{formatGbp(pricingData.latest.xau_gbp_g)}</td><td className="text-right">${formatNum(pricingData.latest.xau_gbp_oz * pricingData.latest.gbp_usd)}</td><td className="text-right">€{formatNum(pricingData.latest.xau_gbp_oz * pricingData.latest.gbp_eur)}</td></tr>
                      <tr className="border-b border-[var(--border)]"><td className="py-2 font-semibold">Silver (XAG)</td><td className="text-right">{formatGbp(pricingData.latest.xag_gbp_oz)}</td><td className="text-right">{formatGbp(pricingData.latest.xag_gbp_g)}</td><td className="text-right">${formatNum(pricingData.latest.xag_gbp_oz * pricingData.latest.gbp_usd)}</td><td className="text-right">€{formatNum(pricingData.latest.xag_gbp_oz * pricingData.latest.gbp_eur)}</td></tr>
                      <tr className="border-b border-[var(--border)]"><td className="py-2 font-semibold">Platinum (XPT)</td><td className="text-right">{formatGbp(pricingData.latest.xpt_gbp_oz)}</td><td className="text-right">{formatGbp(pricingData.latest.xpt_gbp_g)}</td><td className="text-right">${formatNum(pricingData.latest.xpt_gbp_oz * pricingData.latest.gbp_usd)}</td><td className="text-right">€{formatNum(pricingData.latest.xpt_gbp_oz * pricingData.latest.gbp_eur)}</td></tr>
                      <tr><td className="py-2 font-semibold">Palladium (XPD)</td><td className="text-right">{formatGbp(pricingData.latest.xpd_gbp_oz)}</td><td className="text-right">{formatGbp(pricingData.latest.xpd_gbp_g)}</td><td className="text-right">${formatNum(pricingData.latest.xpd_gbp_oz * pricingData.latest.gbp_usd)}</td><td className="text-right">€{formatNum(pricingData.latest.xpd_gbp_oz * pricingData.latest.gbp_eur)}</td></tr>
                    </tbody>
                  </table>
                </div>
              </div>

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <h3 className="font-semibold text-sm mb-3">Gold Carat Breakdown</h3>
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Carat</th><th className="text-right">Purity</th><th className="text-right">GBP / g</th><th className="text-right">GBP / oz</th></tr></thead>
                    <tbody>
                      {Object.values(pricingData.latest.carats as Record<string, any>).map((c) => (
                        <tr key={c.label} className="border-b border-[var(--border)]">
                          <td className="py-2 font-semibold">{c.label}</td><td className="text-right">{formatNum(c.purity * 100)}%</td>
                          <td className="text-right text-[var(--accent)] font-bold">{formatGbp(c.per_g)}</td><td className="text-right">{formatGbp(c.per_oz)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                  <div className="flex justify-between items-center mb-3">
                    <h3 className="font-semibold text-sm">Spot Rate History</h3>
                    <div className="flex gap-1">
                      {[24, 168, 720].map((h) => (
                        <button key={h} onClick={() => setPricingHours(h)} className={`px-2 py-1 rounded text-xs ${pricingHours === h ? "btn-gold font-semibold" : "border border-[var(--border)]"}`}>
                          {h === 24 ? "24h" : h === 168 ? "7d" : "30d"}
                        </button>
                      ))}
                    </div>
                  </div>
                  <SpotChart points={pricingData.history} />
                </div>
              </div>
            </>
          )}

          {view === "review" && (
            <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
              <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] pb-3 mb-4">
                <div className="flex flex-wrap gap-2">
                  {[
                    ["manual_review", "Pending Manual Review"],
                    ["watchlist", "Watchlist"],
                    ["verified", "Verified"],
                    ["purchased", "Purchased"],
                    ["dismissed", "Dismissed"],
                  ].map(([k, lbl]) => (
                    <button key={k} onClick={() => { setReviewTab(k); setReviewPage(1); }} className={`px-3 py-1.5 rounded-lg text-xs font-semibold ${reviewTab === k ? "bg-[#E7B452]/20 text-[var(--accent)]" : "text-slate-400 hover:bg-[#E7B452]/5"}`}>
                      {lbl}
                    </button>
                  ))}
                </div>
                <span className="text-xs text-slate-400">{reviewPagination.total} items • Page {reviewPagination.page} of {reviewPagination.total_pages}</span>
              </div>
              {renderDealsTable(deals, false)}
              {renderPagination(reviewPagination, reviewPageSize, setReviewPage, (sz) => { setReviewPageSize(sz); setReviewPage(1); })}
            </div>
          )}

          {view === "refiners" && refinerData && (
            <div className="space-y-4">
              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  try {
                    await apiFetch("/api/refiners/thresholds", { method: "POST", body: JSON.stringify(thForm) });
                    notify("Thresholds saved.");
                  } catch (err: any) { notify(err.message, true); }
                }}
                className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4 space-y-3"
              >
                <h3 className="font-semibold text-sm">Alert &amp; Profit Thresholds</h3>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                  <div><label className="block text-slate-400 mb-1">Min Net Profit (£)</label><input type="number" disabled={!isAdmin} value={thForm.min_profit_gbp} onChange={(e) => setThForm({ ...thForm, min_profit_gbp: Number(e.target.value) })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                  <div><label className="block text-slate-400 mb-1">Min Margin (%)</label><input type="number" disabled={!isAdmin} value={thForm.min_margin_pct} onChange={(e) => setThForm({ ...thForm, min_margin_pct: Number(e.target.value) })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                  <div><label className="block text-slate-400 mb-1">Fallback Payout (%)</label><input type="number" step="0.1" disabled={!isAdmin} value={thForm.default_refiner_payout_pct} onChange={(e) => setThForm({ ...thForm, default_refiner_payout_pct: Number(e.target.value) })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                </div>
                <div className="flex flex-wrap justify-between items-center gap-2">
                  <label className="flex items-center gap-2 text-xs">
                    <input type="checkbox" disabled={!isAdmin} checked={thForm.alert_exclude_manual_review} onChange={(e) => setThForm({ ...thForm, alert_exclude_manual_review: e.target.checked })} />
                    Exclude Manual Review &amp; Plated Suspects from Automated Alerts
                  </label>
                  {isAdmin && <button type="submit" className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold">Save Thresholds</button>}
                </div>
              </form>

              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4 space-y-3">
                <div className="flex flex-wrap justify-between items-center gap-2">
                  <h3 className="font-semibold text-sm">Refiner Payout Matrix</h3>
                  {isAdmin && (
                    <button
                      onClick={async () => {
                        try {
                          const r = await apiFetch<any>("/api/refiners/rules", { method: "POST", body: JSON.stringify({ default_refiner_id: defaultRefinerId, rules: rulesEdit }) });
                          notify(`Payout matrix saved. Recalculated ${r.recalculated} active deals.`);
                        } catch (err: any) { notify(err.message, true); }
                      }}
                      className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold"
                    >
                      Save Payout Schedule
                    </button>
                  )}
                </div>
                <select disabled={!isAdmin} value={defaultRefinerId} onChange={(e) => setDefaultRefinerId(Number(e.target.value))} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5 text-xs max-w-sm">
                  {refinerData.refiners.map((rf: any) => <option key={rf.id} value={rf.id}>{rf.name}</option>)}
                </select>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Refiner</th><th>Metal</th><th>Carat</th><th>Payout (%)</th><th>Testing Fee (£)</th></tr></thead>
                    <tbody>
                      {rulesEdit.map((rl, idx) => {
                        const rf = refinerData.refiners.find((x: any) => x.id === rl.refiner_id);
                        return (
                          <tr key={rl.id} className="border-b border-[var(--border)]">
                            <td className="py-2">{rf?.name}</td>
                            <td className="font-semibold">{rl.metal}</td>
                            <td><span className="px-2 py-0.5 rounded-full bg-[#E7B452]/15 text-[var(--accent)] font-semibold">{rl.carat}</span></td>
                            <td><input type="number" step="0.1" disabled={!isAdmin} value={rl.payout_pct} onChange={(e) => { const c = [...rulesEdit]; c[idx] = { ...rl, payout_pct: Number(e.target.value) }; setRulesEdit(c); }} className="w-24 rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2 py-1" /></td>
                            <td><input type="number" step="0.5" disabled={!isAdmin} value={rl.testing_fee_gbp} onChange={(e) => { const c = [...rulesEdit]; c[idx] = { ...rl, testing_fee_gbp: Number(e.target.value) }; setRulesEdit(c); }} className="w-24 rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2 py-1" /></td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}

          {view === "sources" && sourcesData && (
            <div className="space-y-4">
              <div className="rounded-xl border border-sky-500/30 bg-sky-500/10 p-3 text-xs text-sky-200">
                <strong>Compliance &amp; Scraping Policy:</strong> Official APIs, approved Partner Feeds, and Python Playwright headless Chromium run only on expressly authorised targets. Restricted sites cannot be enabled for scraping.
              </div>
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4 space-y-3">
                <div className="flex flex-wrap justify-between items-center gap-2">
                  <h3 className="font-semibold text-sm">Source Registry ({sourcesData.sources.length})</h3>
                  <div className="flex flex-wrap gap-2">
                    <button onClick={handlePlaywrightDemo} className="rounded-lg border border-sky-400/60 text-sky-300 px-3 py-1.5 text-xs font-semibold inline-flex items-center gap-1.5 hover:bg-sky-500/10">
                      <Bot className="w-3.5 h-3.5" /> Run Playwright Chromium Scrape
                    </button>
                    <button onClick={() => { setFeedForm({ source_id: String(sourcesData.sources.find((s: any) => s.code === "partner_feed")?.id || sourcesData.sources[0]?.id), format: "csv", content: "" }); setShowFeedModal(true); }} className="rounded-lg btn-gold-outline px-3 py-1.5 text-xs font-semibold inline-flex items-center gap-1.5">
                      <Upload className="w-3.5 h-3.5" /> Import Partner Feed
                    </button>
                    <button onClick={() => handlePollAll(false)} className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold">
                      Poll Now (Sync)
                    </button>
                  </div>
                </div>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Source</th><th>Type</th><th>Permission</th><th>Status</th><th className="text-right">Lots</th><th className="text-right">Controls</th></tr></thead>
                    <tbody>
                      {sourcesData.sources.map((s: any) => (
                        <tr key={s.id} className="border-b border-[var(--border)]">
                          <td className="py-2.5 max-w-sm">
                            <div className="font-semibold">{s.name}</div>
                            <div className="text-[11px] text-slate-400">{s.country_site} • {s.compliance_notes}</div>
                          </td>
                          <td><span className="px-2 py-0.5 rounded-full bg-slate-500/20 text-[10px]">{s.integration_type}</span></td>
                          <td>
                            <span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                              s.permission_status === "approved" ? "bg-green-500/15 text-green-400"
                              : s.permission_status === "restricted_by_terms" ? "bg-red-500/15 text-red-400"
                              : "bg-amber-500/15 text-amber-400"
                            }`}>{s.permission_status}</span>
                          </td>
                          <td><span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${s.is_enabled ? "bg-green-500/15 text-green-400" : "bg-slate-500/20"}`}>{s.is_enabled ? "Enabled" : "Disabled"}</span></td>
                          <td className="text-right font-semibold">{s.listings_total}</td>
                          <td className="text-right">
                            <div className="flex justify-end gap-1.5">
                              {isAdmin && (
                                <button
                                  onClick={async () => {
                                    try {
                                      await apiFetch(`/api/sources/${s.id}/toggle`, { method: "POST", body: JSON.stringify({ is_enabled: !s.is_enabled }) });
                                      toastOrReload();
                                    } catch (e: any) { notify(e.message, true); }
                                    function toastOrReload() { notify(s.is_enabled ? "Disabled." : "Enabled."); loadView("sources"); }
                                  }}
                                  className="rounded border border-[var(--border)] px-2 py-1 text-[11px]"
                                >
                                  {s.is_enabled ? "Disable" : "Enable"}
                                </button>
                              )}
                              <button
                                onClick={async () => {
                                  try {
                                    const r = await apiFetch<any>("/api/sources/poll", { method: "POST", body: JSON.stringify({ source_id: s.id, use_async_celery: false }) });
                                    const first = r.results?.[0];
                                    if (first?.status === "blocked" || first?.status === "error") notify(first.error, true);
                                    else notify(`Poll finished (${first?.status || "ok"}).`);
                                    loadView("sources");
                                  } catch (err: any) {
                                    notify(err.message, true);
                                  }
                                }}
                                className="rounded btn-gold-outline px-2 py-1 text-[11px]"
                              >
                                Poll
                              </button>
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>

              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                <h3 className="font-semibold text-sm mb-3">Celery, Playwright &amp; API Execution Logs</h3>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Started</th><th>Source</th><th>Mode</th><th>Status</th><th className="text-right">Fetched</th><th className="text-right">New/Upd</th><th className="text-right">Alerts</th><th className="text-right">Duration</th><th>Details</th></tr></thead>
                    <tbody>
                      {sourcesData.runs.map((r: any) => (
                        <tr key={r.id} className="border-b border-[var(--border)]">
                          <td className="py-2 text-[11px]">{new Date(r.started_at).toLocaleString()}</td>
                          <td>{r.source_name}</td>
                          <td><span className="px-2 py-0.5 rounded-full bg-slate-500/20 text-[10px]">{r.run_type}</span></td>
                          <td><span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${r.status === "success" ? "bg-green-500/15 text-green-400" : r.status === "warning" ? "bg-amber-500/15 text-amber-400" : "bg-red-500/15 text-red-400"}`}>{r.status}</span></td>
                          <td className="text-right">{r.listings_fetched}</td>
                          <td className="text-right">{r.listings_created}/{r.listings_updated}</td>
                          <td className="text-right">{r.alerts_triggered}</td>
                          <td className="text-right">{r.duration_ms}ms</td>
                          <td className="text-[11px] text-slate-400 max-w-xs truncate">{r.error_message || "OK"}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}

          {view === "alerts" && alertsData && (
            <div className="space-y-4">
              {isAdmin && (
                <form
                  autoComplete="off"
                  onSubmit={async (e) => {
                    e.preventDefault();
                    try {
                      const { _placeholders, ...payload } = intForm;
                      payload.openai_enrichment_enabled = payload.openai_enrichment_enabled === "1";
                      payload.pricing_refresh_seconds = Number(payload.pricing_refresh_seconds || 300);
                      await apiFetch("/api/settings/integrations", { method: "POST", body: JSON.stringify({ data: payload }) });
                      notify("Integration settings encrypted and saved.");
                      loadView("alerts");
                    } catch (err: any) { notify(err.message, true); }
                  }}
                  className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4 space-y-4"
                >
                  <div className="flex flex-wrap justify-between items-center gap-2">
                    <div>
                      <h3 className="font-semibold text-sm">API Vault (Fernet Encrypted) &amp; Telegram Alerts</h3>
                      <p className="text-xs text-slate-400">Secrets are encrypted at rest in PostgreSQL and never exposed raw to the browser. Click any key field to type/paste (autofill protected).</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                      <button type="button" onClick={async () => { try { const r = await apiFetch<any>("/api/alerts/test-telegram", { method: "POST" }); notify(`Telegram test (${r.status}): ${r.message}`); loadView("alerts"); } catch (err: any) { notify(err.message, true); } }} className="rounded-lg btn-gold-outline px-3 py-1.5 text-xs font-semibold">
                        Send Test Telegram
                      </button>
                      <button type="button" onClick={async () => { try { const r = await apiFetch<any>("/api/alerts/dispatch-pending", { method: "POST" }); notify(`Dispatched qualifying deals: ${r.sent} sent, ${r.skipped} skipped, ${r.failed} failed.`, r.failed > 0); loadView("alerts"); } catch (err: any) { notify(err.message, true); } }} className="rounded-lg border border-sky-400/60 text-sky-300 px-3 py-1.5 text-xs font-semibold">
                        Send Pending Deal Alerts
                      </button>
                      <button type="submit" className="rounded-lg btn-gold px-3.5 py-1.5 text-xs font-semibold">Save API Keys</button>
                    </div>
                  </div>
                  {intForm.metals_provider === "simulator" && (intForm._placeholders?.metalpriceapi_key || intForm._placeholders?.goldapi_key) && (
                    <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-2.5 text-xs text-amber-300">
                      Metals API key is saved, but <strong>Metals Provider</strong> is still set to <strong>Simulator Feed</strong>. Switch Metals Provider to <strong>MetalpriceAPI</strong> or <strong>GoldAPI.io</strong> and click Save API Keys + Refresh Spot for live market rates.
                    </div>
                  )}
                  {intForm.ebay_environment === "sandbox" && intForm._placeholders?.ebay_client_id && (
                    <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-2.5 text-xs text-amber-300">
                      eBay credentials are saved, but <strong>eBay Environment</strong> is set to <strong>eBay Sandbox</strong> (<code>api.sandbox.ebay.com</code>), which only holds synthetic test data and returns 0 live gold jewellery listings. Enter <strong>Production App Keys</strong> and switch to <strong>eBay Production</strong> + Save API Keys to fetch live deals.
                    </div>
                  )}
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                    <div>
                      <label className="block text-slate-400 mb-1">Metals Provider</label>
                      <select value={intForm.metals_provider || "simulator"} onChange={(e) => setIntForm({ ...intForm, metals_provider: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5">
                        <option value="simulator">Simulator Feed (Demo)</option><option value="metalpriceapi">MetalpriceAPI</option><option value="goldapi">GoldAPI.io</option>
                      </select>
                    </div>
                    <div>
                      <label className="block text-slate-400 mb-1">Refresh Schedule</label>
                      <select value={intForm.pricing_refresh_seconds || "300"} onChange={(e) => setIntForm({ ...intForm, pricing_refresh_seconds: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5">
                        <option value="60">60s (Paid API Plan)</option><option value="300">300s (5 min)</option><option value="900">900s (15 min)</option>
                      </select>
                    </div>
                    <div><label className="block text-slate-400 mb-1">MetalpriceAPI Key</label><input type="password" name="vault_mp_key" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.metalpriceapi_key || ""} onChange={(e) => setIntForm({ ...intForm, metalpriceapi_key: e.target.value })} placeholder={intForm._placeholders?.metalpriceapi_key || "Enter MetalpriceAPI key"} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div><label className="block text-slate-400 mb-1">GoldAPI.io Key</label><input type="password" name="vault_ga_key" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.goldapi_key || ""} onChange={(e) => setIntForm({ ...intForm, goldapi_key: e.target.value })} placeholder={intForm._placeholders?.goldapi_key || "Enter GoldAPI key"} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div><label className="block text-slate-400 mb-1">ExchangeRate-API Key (Optional)</label><input type="password" name="vault_fx_key" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.exchangerate_api_key || ""} onChange={(e) => setIntForm({ ...intForm, exchangerate_api_key: e.target.value })} placeholder={intForm._placeholders?.exchangerate_api_key || "Optional FX key (Frankfurter FX active by default)"} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div>
                      <label className="block text-slate-400 mb-1">eBay Environment</label>
                      <select value={intForm.ebay_environment || "sandbox"} onChange={(e) => setIntForm({ ...intForm, ebay_environment: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5">
                        <option value="sandbox">eBay Sandbox</option><option value="production">eBay Production</option>
                      </select>
                    </div>
                    <div><label className="block text-slate-400 mb-1">eBay Client ID</label><input type="password" name="vault_ebay_id" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.ebay_client_id || ""} onChange={(e) => setIntForm({ ...intForm, ebay_client_id: e.target.value })} placeholder={intForm._placeholders?.ebay_client_id || "Enter eBay Client ID"} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div><label className="block text-slate-400 mb-1">eBay Client Secret</label><input type="password" name="vault_ebay_secret" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.ebay_client_secret || ""} onChange={(e) => setIntForm({ ...intForm, ebay_client_secret: e.target.value })} placeholder={intForm._placeholders?.ebay_client_secret || "Enter eBay Client Secret"} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div><label className="block text-slate-400 mb-1">Telegram Bot Token</label><input type="password" name="vault_tg_token" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.telegram_bot_token || ""} onChange={(e) => setIntForm({ ...intForm, telegram_bot_token: e.target.value })} placeholder={intForm._placeholders?.telegram_bot_token || "123456:ABC..."} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div><label className="block text-slate-400 mb-1">Telegram Chat ID</label><input name="vault_tg_chat" autoComplete="off" value={intForm.telegram_chat_id || ""} onChange={(e) => setIntForm({ ...intForm, telegram_chat_id: e.target.value })} placeholder="-100123456789" className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                    <div>
                      <label className="block text-slate-400 mb-1">OpenAI Enrichment</label>
                      <select value={intForm.openai_enrichment_enabled || "0"} onChange={(e) => setIntForm({ ...intForm, openai_enrichment_enabled: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5">
                        <option value="0">Disabled (Regex Only)</option><option value="1">Enabled (Ambiguous Listings)</option>
                      </select>
                    </div>
                    <div><label className="block text-slate-400 mb-1">OpenAI Key (Optional)</label><input type="password" name="vault_openai_key" autoComplete="new-password" data-lpignore="true" readOnly onFocus={(e) => e.currentTarget.removeAttribute("readonly")} value={intForm.openai_api_key || ""} onChange={(e) => setIntForm({ ...intForm, openai_api_key: e.target.value })} placeholder={intForm._placeholders?.openai_api_key || "sk-..."} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-1.5" /></div>
                  </div>
                </form>
              )}

              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                <h3 className="font-semibold text-sm mb-3">Alert Delivery Log ({alertsData.logs.length})</h3>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Time</th><th>Channel</th><th>Recipient</th><th>Listing</th><th className="text-right">Profit</th><th>Status</th><th>Response</th></tr></thead>
                    <tbody>
                      {alertsData.logs.map((a: any) => (
                        <tr key={a.id} className="border-b border-[var(--border)]">
                          <td className="py-2 text-[11px]">{new Date(a.created_at).toLocaleString()}</td>
                          <td><span className="px-2 py-0.5 rounded-full bg-sky-500/15 text-sky-400 text-[10px] font-semibold">{a.channel.toUpperCase()}</span></td>
                          <td className="text-[11px]">{a.recipient}</td>
                          <td>{a.listing_title || "System Test"}</td>
                          <td className="text-right">{a.profit_gbp_at_alert !== null ? <strong className="text-green-400">{formatGbp(a.profit_gbp_at_alert)}</strong> : "—"}</td>
                          <td><span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${a.delivery_status === "sent" ? "bg-green-500/15 text-green-400" : a.delivery_status === "simulated" ? "bg-amber-500/15 text-amber-400" : "bg-red-500/15 text-red-400"}`}>{a.delivery_status}</span></td>
                          <td className="text-[11px] text-slate-400 max-w-xs truncate">{a.provider_response}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}

          {view === "users" && usersData && (
            <div className="space-y-4">
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                <div className="flex justify-between items-center mb-3">
                  <h3 className="font-semibold text-sm">Staff &amp; Admin Accounts</h3>
                  <button onClick={() => setShowNewUserModal(true)} className="rounded-lg btn-gold px-3 py-1.5 text-xs font-semibold">+ Create User</button>
                </div>
                <table className="w-full text-xs">
                  <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Name</th><th>Email</th><th>Role</th><th>MFA</th><th>Allowed IPs</th><th>Status</th><th className="text-right">Manage</th></tr></thead>
                  <tbody>
                    {usersData.users.map((u: any) => (
                      <tr key={u.id} className="border-b border-[var(--border)]">
                        <td className="py-2 font-semibold">{u.name}</td><td>{u.email}</td>
                        <td><span className="px-2 py-0.5 rounded-full bg-[#E7B452]/15 text-[var(--accent)] text-[10px] font-semibold">{u.role.toUpperCase()}</span></td>
                        <td><span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${u.mfa_enabled ? "bg-green-500/15 text-green-400" : "bg-amber-500/15 text-amber-400"}`}>{u.mfa_enabled ? "Enrolled" : "Not Set"}</span></td>
                        <td className="text-[11px] text-slate-400">{u.allowed_ips || "Any IP"}</td>
                        <td><span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${u.is_active ? "bg-green-500/15 text-green-400" : "bg-red-500/15 text-red-400"}`}>{u.is_active ? "Active" : "Disabled"}</span></td>
                        <td className="text-right"><button onClick={() => { setEditUserObj(u); setEditUserForm({ role: u.role, is_active: u.is_active, allowed_ips: u.allowed_ips || "", new_password: "", reset_mfa: false }); }} className="rounded btn-gold-outline px-2.5 py-1 text-[11px]">Manage</button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-card)] p-4">
                <h3 className="font-semibold text-sm mb-3">Security &amp; Override Audit Trail</h3>
                <div className="overflow-x-auto">
                  <table className="w-full text-xs">
                    <thead><tr className="border-b border-[var(--border)] text-left text-slate-400"><th className="py-2">Time</th><th>User</th><th>Action</th><th>Entity</th><th>IP</th><th>Details</th></tr></thead>
                    <tbody>
                      {usersData.audit_logs.map((l: any) => (
                        <tr key={l.id} className="border-b border-[var(--border)]">
                          <td className="py-2 text-[11px]">{new Date(l.created_at).toLocaleString()}</td>
                          <td className="text-[11px]">{l.user_email || "System/Celery"}</td>
                          <td><span className="px-2 py-0.5 rounded-full bg-sky-500/15 text-sky-300 text-[10px] font-semibold">{l.action}</span></td>
                          <td className="text-[11px] text-slate-400">{l.entity_type} {l.entity_id ? `#${l.entity_id}` : ""}</td>
                          <td className="text-[11px] text-slate-400">{l.ip_address}</td>
                          <td className="text-[11px] text-slate-400 max-w-xs truncate">{l.details_json}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}
        </main>
      </div>

      {/* Modals */}
      {inspectDealId !== null && <DealModal dealId={inspectDealId} onClose={() => setInspectDealId(null)} onChanged={() => loadView(view)} notify={notify} />}
      {showSecurityModal && <SecurityModal user={user} clientIp={initialIp} onClose={() => setShowSecurityModal(false)} onUpdated={refreshMe} notify={notify} />}

      {showFeedModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4" onClick={() => setShowFeedModal(false)}>
          <div className="w-full max-w-xl rounded-2xl border border-[var(--border)] bg-[var(--bg-card)] p-5 space-y-4" onClick={(e) => e.stopPropagation()}>
            <div className="flex justify-between items-center"><h3 className="font-semibold text-sm">Import Approved Partner Feed (JSON / CSV)</h3><button onClick={() => setShowFeedModal(false)}><X className="w-4 h-4" /></button></div>
            <form
              onSubmit={async (e) => {
                e.preventDefault();
                try {
                  const r = await apiFetch<any>("/api/sources/import-feed", { method: "POST", body: JSON.stringify({ ...feedForm, source_id: Number(feedForm.source_id) }) });
                  notify(`Imported ${r.stats.fetched} lots: ${r.stats.created} created, ${r.stats.alerts} alerts.`);
                  setShowFeedModal(false);
                  loadView("sources");
                } catch (err: any) { notify(err.message, true); }
              }}
              className="space-y-3 text-xs"
            >
              <div className="grid grid-cols-2 gap-3">
                <select value={feedForm.source_id} onChange={(e) => setFeedForm({ ...feedForm, source_id: e.target.value })} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5">
                  {(sourcesData?.sources || []).filter((s: any) => s.permission_status !== "restricted_by_terms").map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}
                </select>
                <select value={feedForm.format} onChange={(e) => setFeedForm({ ...feedForm, format: e.target.value })} className="rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-2.5 py-1.5">
                  <option value="csv">CSV</option><option value="json">JSON</option>
                </select>
              </div>
              <div className="flex justify-end">
                <button type="button" onClick={() => setFeedForm({ ...feedForm, format: "csv", content: 'lot_number,title,description,currency,ask_price,shipping,buyer_premium_pct,carat,weight_g,listing_url\nLOT-901,"22ct Gold Wedding Band 916","Solid 22ct hallmarked 916, net weight 11.4g",GBP,510,12,15,22ct,11.4,http://localhost:3000#lot-901' })} className="text-[var(--accent)] hover:underline">
                  Load Sample CSV
                </button>
              </div>
              <textarea rows={7} value={feedForm.content} onChange={(e) => setFeedForm({ ...feedForm, content: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] p-2.5 font-mono" />
              <button type="submit" className="w-full rounded-lg btn-gold py-2 font-semibold">Parse &amp; Ingest Lots</button>
            </form>
          </div>
        </div>
      )}

      {showNewUserModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4" onClick={() => setShowNewUserModal(false)}>
          <div className="w-full max-w-md rounded-2xl border border-[var(--border)] bg-[var(--bg-card)] p-5 space-y-3" onClick={(e) => e.stopPropagation()}>
            <h3 className="font-semibold text-sm">Create Staff / Admin Account</h3>
            <form
              onSubmit={async (e) => {
                e.preventDefault();
                try {
                  await apiFetch("/api/users", { method: "POST", body: JSON.stringify(newUser) });
                  notify("User created.");
                  setShowNewUserModal(false);
                  loadView("users");
                } catch (err: any) { notify(err.message, true); }
              }}
              className="space-y-3 text-xs"
            >
              <input required placeholder="Full Name" value={newUser.name} onChange={(e) => setNewUser({ ...newUser, name: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2" />
              <input required type="email" placeholder="Work Email" value={newUser.email} onChange={(e) => setNewUser({ ...newUser, email: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2" />
              <input required type="password" minLength={8} placeholder="Password (8+ chars)" value={newUser.password} onChange={(e) => setNewUser({ ...newUser, password: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2" />
              <select value={newUser.role} onChange={(e) => setNewUser({ ...newUser, role: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2"><option value="staff">Staff</option><option value="admin">Admin</option></select>
              <input placeholder="Allowed IPs/CIDRs (optional)" value={newUser.allowed_ips} onChange={(e) => setNewUser({ ...newUser, allowed_ips: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2" />
              <button type="submit" className="w-full rounded-lg btn-gold py-2 font-semibold">Create User</button>
            </form>
          </div>
        </div>
      )}

      {editUserObj && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4" onClick={() => setEditUserObj(null)}>
          <div className="w-full max-w-md rounded-2xl border border-[var(--border)] bg-[var(--bg-card)] p-5 space-y-3" onClick={(e) => e.stopPropagation()}>
            <h3 className="font-semibold text-sm">Manage {editUserObj.email}</h3>
            <form
              onSubmit={async (e) => {
                e.preventDefault();
                try {
                  await apiFetch(`/api/users/${editUserObj.id}`, { method: "POST", body: JSON.stringify(editUserForm) });
                  notify("User updated.");
                  setEditUserObj(null);
                  loadView("users");
                } catch (err: any) { notify(err.message, true); }
              }}
              className="space-y-3 text-xs"
            >
              <select value={editUserForm.role} onChange={(e) => setEditUserForm({ ...editUserForm, role: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2"><option value="staff">Staff</option><option value="admin">Admin</option></select>
              <select value={editUserForm.is_active ? "1" : "0"} onChange={(e) => setEditUserForm({ ...editUserForm, is_active: e.target.value === "1" })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2"><option value="1">Active</option><option value="0">Disabled</option></select>
              <input placeholder="Allowed IPs (blank = unrestricted)" value={editUserForm.allowed_ips} onChange={(e) => setEditUserForm({ ...editUserForm, allowed_ips: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2" />
              <input type="password" placeholder="New password (optional)" value={editUserForm.new_password} onChange={(e) => setEditUserForm({ ...editUserForm, new_password: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-elev)] px-3 py-2" />
              <label className="flex items-center gap-2"><input type="checkbox" checked={editUserForm.reset_mfa} onChange={(e) => setEditUserForm({ ...editUserForm, reset_mfa: e.target.checked })} /> Reset TOTP MFA</label>
              <button type="submit" className="w-full rounded-lg btn-gold py-2 font-semibold">Save Changes</button>
            </form>
          </div>
        </div>
      )}

      {/* Toasts */}
      <div className="fixed right-4 bottom-4 z-50 space-y-2">
        {toasts.map((t) => (
          <div key={t.id} className={`rounded-xl border border-[var(--border)] border-l-4 ${t.err ? "border-l-red-500" : "border-l-green-500"} bg-[var(--bg-elev)] px-4 py-2.5 text-xs shadow-xl max-w-sm`}>
            {t.msg}
          </div>
        ))}
      </div>
    </div>
  );
}
