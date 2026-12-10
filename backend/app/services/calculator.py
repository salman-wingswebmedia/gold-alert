from __future__ import annotations

from sqlalchemy.orm import Session

from app.models import Listing, MetalRateHistory, Refiner, RefinerPayoutRule
from app.security import get_setting
from app.services.pricing import convert_to_gbp, latest_rate


def get_default_refiner(db: Session) -> Refiner | None:
    return (
        db.query(Refiner)
        .filter(Refiner.is_active.is_(True))
        .order_by(Refiner.is_default.desc(), Refiner.id.asc())
        .first()
    )


def get_payout_rule(db: Session, refiner_id: int | None, metal: str = "XAU", carat: str | None = None) -> tuple[float, float]:
    if refiner_id:
        if carat:
            rule = (
                db.query(RefinerPayoutRule)
                .filter(RefinerPayoutRule.refiner_id == refiner_id, RefinerPayoutRule.metal == metal, RefinerPayoutRule.carat == carat)
                .first()
            )
            if rule:
                return float(rule.payout_pct), float(rule.testing_fee_gbp)
        fallback = (
            db.query(RefinerPayoutRule)
            .filter(RefinerPayoutRule.refiner_id == refiner_id, RefinerPayoutRule.metal == metal, RefinerPayoutRule.carat == "ALL")
            .first()
        )
        if fallback:
            return float(fallback.payout_pct), float(fallback.testing_fee_gbp)
    return (
        float(get_setting(db, "default_refiner_payout_pct", 96.5)),
        float(get_setting(db, "default_testing_fee_gbp", 0.0)),
    )


def calculate_deal(db: Session, data: dict, rate: MetalRateHistory | None = None) -> dict:
    rate = rate or latest_rate(db)
    spot_24ct_g = float(rate.carat_24_gbp_g) if rate else 68.33
    rate_id = rate.id if rate else None

    curr = str(data.get("native_currency") or "GBP").upper()
    ask_native = float(data.get("ask_price_native") or 0.0)
    ship_native = float(data.get("shipping_native") or 0.0)
    prem_native = float(data.get("buyer_premium_native") or 0.0)
    tax_native = float(data.get("taxes_native") or 0.0)

    ask_gbp = float(data["ask_price_gbp"]) if data.get("ask_price_gbp") is not None else convert_to_gbp(ask_native, curr, rate)
    ship_gbp = float(data["shipping_gbp"]) if data.get("shipping_gbp") is not None else convert_to_gbp(ship_native, curr, rate)
    prem_gbp = float(data["buyer_premium_gbp"]) if data.get("buyer_premium_gbp") is not None else convert_to_gbp(prem_native, curr, rate)
    tax_gbp = float(data["taxes_gbp"]) if data.get("taxes_gbp") is not None else convert_to_gbp(tax_native, curr, rate)

    refiner_id = data.get("refiner_id")
    if not refiner_id:
        def_ref = get_default_refiner(db)
        refiner_id = def_ref.id if def_ref else None

    rule_pct, rule_fee = get_payout_rule(db, refiner_id, "XAU", data.get("stated_carat"))
    payout_pct = float(data["refiner_payout_pct"]) if data.get("refiner_payout_pct") is not None else rule_pct
    test_cost = float(data["testing_refining_cost_gbp"]) if data.get("testing_refining_cost_gbp") is not None else rule_fee
    other_cost = float(data.get("other_costs_gbp") or 0.0)

    total_cost = round(ask_gbp + ship_gbp + prem_gbp + tax_gbp + test_cost + other_cost, 2)

    net_w = float(data["net_gold_weight_g"]) if data.get("net_gold_weight_g") is not None else None
    purity = float(data["purity_fraction"]) if data.get("purity_fraction") is not None else None
    is_plated = bool(data.get("is_plated_suspect"))

    fine_gold = None
    melt_val = None
    est_payout = None
    est_profit = None
    margin_pct = None

    if not is_plated and net_w is not None and net_w > 0 and purity is not None and purity > 0:
        fine_gold = round(net_w * purity, 4)
        melt_val = round(fine_gold * spot_24ct_g, 2)
        est_payout = round(melt_val * (payout_pct / 100.0), 2)
        est_profit = round(est_payout - total_cost, 2)
        margin_pct = round((est_profit / total_cost) * 100.0, 2) if total_cost > 0 else 0.0

    return {
        "rate_snapshot_id": rate_id,
        "spot_24ct_gbp_g": spot_24ct_g,
        "ask_price_gbp": round(ask_gbp, 2),
        "shipping_gbp": round(ship_gbp, 2),
        "buyer_premium_gbp": round(prem_gbp, 2),
        "taxes_gbp": round(tax_gbp, 2),
        "testing_refining_cost_gbp": round(test_cost, 2),
        "other_costs_gbp": round(other_cost, 2),
        "total_cost_gbp": total_cost,
        "refiner_id": refiner_id,
        "refiner_payout_pct": round(payout_pct, 3),
        "fine_gold_grams": fine_gold,
        "melt_value_gbp": melt_val,
        "estimated_payout_gbp": est_payout,
        "estimated_profit_gbp": est_profit,
        "margin_pct": margin_pct,
    }


def meets_alert_threshold(db: Session, listing: Listing) -> bool:
    if listing.is_plated_suspect or listing.availability_status != "active":
        return False
    excl_manual = bool(get_setting(db, "alert_exclude_manual_review", True))
    if excl_manual and listing.confidence_status == "manual_review":
        return False
    if listing.estimated_profit_gbp is None or listing.margin_pct is None:
        return False

    min_profit = float(get_setting(db, "min_profit_gbp", 50.0))
    min_margin = float(get_setting(db, "min_margin_pct", 20.0))
    return (listing.estimated_profit_gbp >= min_profit) and (listing.margin_pct >= min_margin)


def recalculate_active_deals(db: Session, rate: MetalRateHistory | None = None) -> int:
    rate = rate or latest_rate(db)
    if not rate:
        return 0
    rows = db.query(Listing).filter(Listing.availability_status == "active", Listing.workflow_status != "purchased").all()
    count = 0
    for row in rows:
        calc = calculate_deal(
            db,
            {
                "native_currency": row.native_currency,
                "ask_price_native": row.ask_price_native,
                "shipping_native": row.shipping_native,
                "buyer_premium_native": row.buyer_premium_native,
                "taxes_native": row.taxes_native,
                "testing_refining_cost_gbp": row.testing_refining_cost_gbp,
                "other_costs_gbp": row.other_costs_gbp,
                "stated_carat": row.stated_carat,
                "purity_fraction": row.purity_fraction,
                "net_gold_weight_g": row.net_gold_weight_g,
                "is_plated_suspect": row.is_plated_suspect,
                "refiner_id": row.refiner_id,
            },
            rate,
        )
        row.ask_price_gbp = calc["ask_price_gbp"]
        row.shipping_gbp = calc["shipping_gbp"]
        row.buyer_premium_gbp = calc["buyer_premium_gbp"]
        row.taxes_gbp = calc["taxes_gbp"]
        row.fine_gold_grams = calc["fine_gold_grams"]
        row.melt_value_gbp = calc["melt_value_gbp"]
        row.refiner_payout_pct = calc["refiner_payout_pct"]
        row.estimated_payout_gbp = calc["estimated_payout_gbp"]
        row.total_cost_gbp = calc["total_cost_gbp"]
        row.estimated_profit_gbp = calc["estimated_profit_gbp"]
        row.margin_pct = calc["margin_pct"]
        row.rate_snapshot_id = calc["rate_snapshot_id"]
        count += 1
    db.commit()
    return count
