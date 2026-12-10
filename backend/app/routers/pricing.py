from __future__ import annotations

from fastapi import APIRouter, Depends, Query, Request
from pydantic import BaseModel
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import User
from app.schemas import QuickCalcRequest
from app.security import get_current_user, get_setting, log_audit
from app.services.calculator import calculate_deal, recalculate_active_deals
from app.services.pricing import (
    CARAT_FRACTIONS,
    fetch_and_store_rates,
    latest_rate,
    rate_history,
    recent_snapshots,
    serialize_rate,
)

router = APIRouter(prefix="/api/pricing", tags=["pricing"])


class RefreshRatesRequest(BaseModel):
    recalculate: bool = True


@router.get("")
def pricing_index(hours: int = Query(default=168, ge=1, le=720), user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    cur = latest_rate(db) or fetch_and_store_rates(db, "simulator")
    return {
        "ok": True,
        "latest": serialize_rate(cur),
        "history": rate_history(db, hours, 180),
        "snapshots": recent_snapshots(db, 30),
        "config": {
            "provider": str(get_setting(db, "metals_provider", "simulator")),
            "refresh_seconds": int(get_setting(db, "pricing_refresh_seconds", 300)),
        },
    }


@router.post("/refresh")
def refresh_rates(payload: RefreshRatesRequest, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    rate = fetch_and_store_rates(db)
    recalc = recalculate_active_deals(db, rate) if payload.recalculate else 0
    log_audit(db, "rates_refreshed", "metal_rate_history", rate.id, {"provider": rate.provider, "recalculated": recalc}, user=user, request=request)
    return {"ok": True, "rate": serialize_rate(rate), "recalculated_deals": recalc}


@router.post("/recalculate")
def recalculate_all(request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    updated = recalculate_active_deals(db)
    log_audit(db, "deals_recalculated", "listings", None, {"updated": updated}, user=user, request=request)
    return {"ok": True, "updated": updated}


@router.post("/simulate-calc")
def quick_calc(payload: QuickCalcRequest, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    purity = CARAT_FRACTIONS.get(payload.stated_carat, 0.375)
    net_g = max(0.0, payload.gross_weight_g - max(0.0, payload.stone_deduction_g))
    buyer_prem = round(max(0.0, payload.ask_price) * (max(0.0, payload.buyer_premium_pct) / 100.0), 2)

    result = calculate_deal(
        db,
        {
            "native_currency": payload.currency,
            "ask_price_native": max(0.0, payload.ask_price),
            "shipping_native": max(0.0, payload.shipping),
            "buyer_premium_native": buyer_prem,
            "taxes_native": max(0.0, payload.taxes),
            "testing_refining_cost_gbp": max(0.0, payload.testing_cost_gbp),
            "other_costs_gbp": max(0.0, payload.other_costs_gbp),
            "stated_carat": payload.stated_carat,
            "purity_fraction": purity,
            "net_gold_weight_g": net_g,
            "refiner_id": payload.refiner_id,
            "refiner_payout_pct": payload.payout_pct,
        },
    )
    return {"ok": True, "net_gold_weight_g": round(net_g, 3), "result": result}
