from __future__ import annotations

from fastapi import APIRouter, Depends, Request
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import Refiner, RefinerPayoutRule, User
from app.schemas import SaveRefinerRulesRequest, SaveThresholdsRequest
from app.security import get_current_user, get_setting, log_audit, require_admin, set_setting
from app.services.calculator import recalculate_active_deals

router = APIRouter(prefix="/api/refiners", tags=["refiners"])


@router.get("")
def refiners_index(user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    refiners = db.query(Refiner).order_by(Refiner.is_default.desc(), Refiner.id.asc()).all()
    rules = db.query(RefinerPayoutRule).order_by(RefinerPayoutRule.refiner_id.asc(), RefinerPayoutRule.metal.asc(), RefinerPayoutRule.id.asc()).all()
    return {
        "ok": True,
        "refiners": [{"id": r.id, "name": r.name, "code": r.code, "is_default": r.is_default, "is_active": r.is_active, "notes": r.notes} for r in refiners],
        "rules": [{"id": rl.id, "refiner_id": rl.refiner_id, "metal": rl.metal, "carat": rl.carat, "payout_pct": rl.payout_pct, "testing_fee_gbp": rl.testing_fee_gbp} for rl in rules],
        "thresholds": {
            "min_profit_gbp": float(get_setting(db, "min_profit_gbp", 50.0)),
            "min_margin_pct": float(get_setting(db, "min_margin_pct", 20.0)),
            "default_refiner_payout_pct": float(get_setting(db, "default_refiner_payout_pct", 96.5)),
            "default_testing_fee_gbp": float(get_setting(db, "default_testing_fee_gbp", 0.0)),
            "alert_exclude_manual_review": bool(get_setting(db, "alert_exclude_manual_review", True)),
        },
    }


@router.post("/rules")
def save_rules(payload: SaveRefinerRulesRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    if payload.default_refiner_id:
        for rf in db.query(Refiner).all():
            rf.is_default = (rf.id == payload.default_refiner_id)

    for item in payload.rules:
        pct = max(50.0, min(100.0, float(item.payout_pct)))
        fee = max(0.0, float(item.testing_fee_gbp))
        existing = (
            db.query(RefinerPayoutRule)
            .filter(RefinerPayoutRule.refiner_id == item.refiner_id, RefinerPayoutRule.metal == item.metal, RefinerPayoutRule.carat == item.carat)
            .first()
        )
        if existing:
            existing.payout_pct = pct
            existing.testing_fee_gbp = fee
            existing.updated_by = admin.id
        else:
            db.add(RefinerPayoutRule(refiner_id=item.refiner_id, metal=item.metal, carat=item.carat, payout_pct=pct, testing_fee_gbp=fee, updated_by=admin.id))
    db.commit()

    recalc = recalculate_active_deals(db)
    log_audit(db, "refiner_rules_updated", "refiner_payout_rules", payload.default_refiner_id, {"recalculated": recalc}, user=admin, request=request)
    return {"ok": True, "recalculated": recalc}


@router.post("/thresholds")
def save_thresholds(payload: SaveThresholdsRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    set_setting(db, "min_profit_gbp", max(0.0, payload.min_profit_gbp), admin.id)
    set_setting(db, "min_margin_pct", max(0.0, payload.min_margin_pct), admin.id)
    set_setting(db, "default_refiner_payout_pct", max(50.0, min(100.0, payload.default_refiner_payout_pct)), admin.id)
    set_setting(db, "default_testing_fee_gbp", max(0.0, payload.default_testing_fee_gbp), admin.id)
    set_setting(db, "alert_exclude_manual_review", payload.alert_exclude_manual_review, admin.id)
    log_audit(db, "thresholds_updated", "system_settings", None, payload.model_dump(), user=admin, request=request)
    return {"ok": True}
