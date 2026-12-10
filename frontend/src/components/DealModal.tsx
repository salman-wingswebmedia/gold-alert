"use client";

import { FormEvent, useEffect, useState } from "react";
import { X, ExternalLink } from "lucide-react";
import { apiFetch, Deal, formatGbp, formatNum } from "@/lib/api";

export function DealModal({
  dealId,
  onClose,
  onChanged,
  notify,
}: {
  dealId: number;
  onClose: () => void;
  onChanged: () => void;
  notify: (msg: string, err?: boolean) => void;
}) {
  const [deal, setDeal] = useState<Deal | null>(null);
  const [overrides, setOverrides] = useState<any[]>([]);
  const [form, setForm] = useState({
    stated_carat: "",
    gross_weight_g: "",
    stone_deduction_g: "0",
    net_gold_weight_g: "",
    shipping_gbp: "0",
    buyer_premium_gbp: "0",
    taxes_gbp: "0",
    testing_refining_cost_gbp: "0",
    confidence_status: "explicit",
    is_plated_suspect: "0",
    reason: "Staff verified description & hallmark photos",
    staff_notes: "",
  });

  async function load() {
    try {
      const res = await apiFetch<any>(`/api/deals/${dealId}`);
      const d: Deal = res.deal;
      setDeal(d);
      setOverrides(res.overrides || []);
      setForm({
        stated_carat: d.stated_carat || "",
        gross_weight_g: d.gross_weight_g !== null ? String(d.gross_weight_g) : "",
        stone_deduction_g: String(d.stone_deduction_g ?? 0),
        net_gold_weight_g: d.net_gold_weight_g !== null ? String(d.net_gold_weight_g) : "",
        shipping_gbp: String(d.shipping_gbp ?? 0),
        buyer_premium_gbp: String(d.buyer_premium_gbp ?? 0),
        taxes_gbp: String(d.taxes_gbp ?? 0),
        testing_refining_cost_gbp: String(d.testing_refining_cost_gbp ?? 0),
        confidence_status: d.confidence_status || "explicit",
        is_plated_suspect: d.is_plated_suspect ? "1" : "0",
        reason: "Staff verified description & hallmark photos",
        staff_notes: d.staff_notes || "",
      });
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  useEffect(() => { load(); }, [dealId]);

  async function submitOverride(e: FormEvent) {
    e.preventDefault();
    try {
      await apiFetch(`/api/deals/${dealId}/override`, {
        method: "POST",
        body: JSON.stringify({
          stated_carat: form.stated_carat || null,
          gross_weight_g: form.gross_weight_g !== "" ? Number(form.gross_weight_g) : null,
          stone_deduction_g: Number(form.stone_deduction_g || 0),
          net_gold_weight_g: form.net_gold_weight_g !== "" ? Number(form.net_gold_weight_g) : null,
          shipping_gbp: Number(form.shipping_gbp || 0),
          buyer_premium_gbp: Number(form.buyer_premium_gbp || 0),
          taxes_gbp: Number(form.taxes_gbp || 0),
          testing_refining_cost_gbp: Number(form.testing_refining_cost_gbp || 0),
          confidence_status: form.confidence_status,
          is_plated_suspect: form.is_plated_suspect === "1",
          reason: form.reason,
          staff_notes: form.staff_notes,
        }),
      });
      notify("Manual assay override saved and deal recalculated.");
      await load();
      onChanged();
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function setWorkflow(wf: string) {
    let purchasedPrice: number | null = null;
    if (wf === "purchased" && deal) {
      const val = prompt("Enter actual purchase price paid (£ GBP):", String(deal.ask_price_gbp));
      if (val === null) return;
      purchasedPrice = Number(val);
    }
    try {
      await apiFetch(`/api/deals/${dealId}/workflow`, {
        method: "POST",
        body: JSON.stringify({ workflow_status: wf, purchased_price_gbp: purchasedPrice }),
      });
      notify(`Listing moved to ${wf}.`);
      onChanged();
      onClose();
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  async function sendAlert() {
    try {
      const r = await apiFetch<any>(`/api/deals/${dealId}/alert-test`, { method: "POST" });
      notify(`Telegram dispatch status: ${r.dispatch?.status || "ok"}`);
    } catch (e: any) {
      notify(e.message, true);
    }
  }

  return (
    <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4" onClick={onClose}>
      <div className="w-full max-w-4xl max-h-[92vh] overflow-y-auto rounded-2xl border border-[var(--border)] bg-[var(--bg-card)] shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between px-5 py-4 border-b border-[var(--border)]">
          <h3 className="font-semibold text-base">Inspect &amp; Assay Override • #{dealId}</h3>
          <button onClick={onClose} className="p-1 rounded-lg border border-[var(--border)] hover:bg-white/5"><X className="w-4 h-4" /></button>
        </div>

        {!deal ? (
          <div className="p-6 text-sm text-slate-400">Loading deal details...</div>
        ) : (
          <div className="p-5 space-y-4">
            <div className="flex flex-wrap gap-4 justify-between items-start">
              <div className="flex-1 min-w-[260px]">
                <div className="text-xs text-slate-400">{deal.source_name} • ID: {deal.external_listing_id}</div>
                <h4 className="text-base font-bold mt-1 mb-2">{deal.title}</h4>
                <div className="flex flex-wrap gap-2 items-center">
                  <span className="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-blue-500/15 text-blue-300">{deal.confidence_status.toUpperCase()} ({deal.confidence_score}%)</span>
                  <span className="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-slate-500/20 text-slate-300">{deal.workflow_status}</span>
                  {deal.listing_url && (
                    <a href={deal.listing_url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 rounded-lg border border-yellow-500/60 px-2.5 py-1 text-xs text-yellow-400 hover:bg-yellow-500/10">
                      Open Listing <ExternalLink className="w-3 h-3" />
                    </a>
                  )}
                </div>
              </div>
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-3.5 min-w-[210px]">
                <div className="text-xs text-slate-400">Estimated Net Profit</div>
                <div className={`text-2xl font-bold ${(deal.estimated_profit_gbp || 0) >= 0 ? "text-green-400" : "text-red-400"}`}>
                  {formatGbp(deal.estimated_profit_gbp)}
                </div>
                <div className="text-xs text-slate-400">
                  Margin: {deal.margin_pct !== null ? `${formatNum(deal.margin_pct, 1)}%` : "—"} • Payout: {formatGbp(deal.estimated_payout_gbp)}
                </div>
              </div>
            </div>

            {deal.is_plated_suspect && (
              <div className="rounded-xl border border-red-500/40 bg-red-500/10 p-3 text-xs text-red-300">
                <strong>PLATED / FILLED RISK:</strong> {deal.plated_flags.join(", ")}
              </div>
            )}
            {deal.has_non_gold_components && (
              <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-300">
                <strong>NON-GOLD COMPONENTS:</strong> {deal.non_gold_flags.join(", ")}. Deduct stone/movement weight before buying.
              </div>
            )}
            {deal.review_reasons.length > 0 && (
              <div className="rounded-xl border border-sky-500/40 bg-sky-500/10 p-3 text-xs text-sky-300">
                <strong>Parser Review Notes:</strong>
                <ul className="list-disc ml-5 mt-1 space-y-0.5">
                  {deal.review_reasons.map((r, i) => <li key={i}>{r}</li>)}
                </ul>
              </div>
            )}

            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-3">
                <div className="text-[11px] font-bold text-slate-400 mb-1">LISTING DESCRIPTION</div>
                <div className="text-xs whitespace-pre-wrap max-h-36 overflow-y-auto">{deal.description || "No description provided."}</div>
              </div>
              <div className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-3 space-y-1 text-xs">
                <div className="text-[11px] font-bold text-slate-400 mb-1">PARSER EVIDENCE &amp; COSTS</div>
                <div><strong>Purity Evidence:</strong> {deal.purity_evidence || "None"}</div>
                <div><strong>Weight Evidence:</strong> {deal.weight_evidence || "None"}</div>
                <div>
                  <strong>Costs:</strong> Ask {formatGbp(deal.ask_price_gbp)} + Ship {formatGbp(deal.shipping_gbp)} + Prem {formatGbp(deal.buyer_premium_gbp)} + Tax {formatGbp(deal.taxes_gbp)} + Test {formatGbp(deal.testing_refining_cost_gbp)} = <strong>{formatGbp(deal.total_cost_gbp)}</strong>
                </div>
                <div><strong>Fine Gold:</strong> {deal.fine_gold_grams !== null ? `${formatNum(deal.fine_gold_grams, 3)}g` : "—"} • <strong>Melt Value:</strong> {formatGbp(deal.melt_value_gbp)}</div>
              </div>
            </div>

            <form onSubmit={submitOverride} className="rounded-xl border border-[var(--border)] bg-[var(--bg-elev)] p-4 space-y-3">
              <div className="text-xs font-bold">Manual Verification &amp; Assay Override (Audited)</div>
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Stated Carat</label>
                  <select value={form.stated_carat} onChange={(e) => setForm({ ...form, stated_carat: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs">
                    <option value="">-- Select --</option>
                    {["9ct", "14ct", "18ct", "21ct", "22ct", "24ct"].map((c) => <option key={c} value={c}>{c}</option>)}
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Gross Weight (g)</label>
                  <input type="number" step="0.001" value={form.gross_weight_g} onChange={(e) => setForm({ ...form, gross_weight_g: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Stone Deduction (g)</label>
                  <input type="number" step="0.001" value={form.stone_deduction_g} onChange={(e) => setForm({ ...form, stone_deduction_g: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Net Gold Weight (g)</label>
                  <input type="number" step="0.001" value={form.net_gold_weight_g} onChange={(e) => setForm({ ...form, net_gold_weight_g: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Shipping (£)</label>
                  <input type="number" step="0.01" value={form.shipping_gbp} onChange={(e) => setForm({ ...form, shipping_gbp: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Buyer Premium (£)</label>
                  <input type="number" step="0.01" value={form.buyer_premium_gbp} onChange={(e) => setForm({ ...form, buyer_premium_gbp: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Taxes / VAT (£)</label>
                  <input type="number" step="0.01" value={form.taxes_gbp} onChange={(e) => setForm({ ...form, taxes_gbp: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Testing / Refining (£)</label>
                  <input type="number" step="0.01" value={form.testing_refining_cost_gbp} onChange={(e) => setForm({ ...form, testing_refining_cost_gbp: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Confidence Status</label>
                  <select value={form.confidence_status} onChange={(e) => setForm({ ...form, confidence_status: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs">
                    <option value="explicit">Explicit (Verified)</option>
                    <option value="parsed">Parsed</option>
                    <option value="manual_review">Manual Review</option>
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Plated Risk</label>
                  <select value={form.is_plated_suspect} onChange={(e) => setForm({ ...form, is_plated_suspect: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs">
                    <option value="0">Solid Gold Confirmed</option>
                    <option value="1">Plated / Filled Suspect</option>
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] text-slate-400 mb-1">Override Reason</label>
                  <input value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />
                </div>
              </div>

              <textarea rows={2} value={form.staff_notes} onChange={(e) => setForm({ ...form, staff_notes: e.target.value })} placeholder="Staff notes..." className="w-full rounded-lg border border-[var(--border)] bg-[var(--bg-card)] px-2.5 py-1.5 text-xs" />

              <div className="flex flex-wrap gap-2 justify-between items-center">
                <div className="flex flex-wrap gap-2">
                  <button type="submit" className="rounded-lg bg-gradient-to-r from-yellow-400 to-amber-600 text-slate-950 px-3.5 py-1.5 text-xs font-semibold">
                    Save Override &amp; Recalculate
                  </button>
                  <button type="button" onClick={sendAlert} className="rounded-lg border border-yellow-500/60 text-yellow-400 px-3 py-1.5 text-xs font-semibold">
                    Send Telegram Alert
                  </button>
                </div>
                <div className="flex flex-wrap gap-1.5">
                  <button type="button" onClick={() => setWorkflow("watchlist")} className="rounded-lg border border-[var(--border)] px-2.5 py-1 text-xs">Watchlist</button>
                  <button type="button" onClick={() => setWorkflow("verified")} className="rounded-lg border border-[var(--border)] px-2.5 py-1 text-xs">Verify</button>
                  <button type="button" onClick={() => setWorkflow("purchased")} className="rounded-lg border border-[var(--border)] px-2.5 py-1 text-xs">Purchased</button>
                  <button type="button" onClick={() => setWorkflow("dismissed")} className="rounded-lg bg-red-500/15 text-red-400 px-2.5 py-1 text-xs">Dismiss</button>
                </div>
              </div>
            </form>

            {overrides.length > 0 && (
              <div className="text-xs space-y-1">
                <div className="font-bold text-slate-400">OVERRIDE AUDIT HISTORY</div>
                {overrides.map((o) => (
                  <div key={o.id} className="text-slate-400">
                    • <strong>{o.user_name}</strong> ({new Date(o.created_at).toLocaleString()}): {o.reason} <code>{o.field_changes_json}</code>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
