from __future__ import annotations

import json
from datetime import datetime, timezone
from fastapi import APIRouter, Depends, HTTPException, Query, Request
from sqlalchemy import asc, desc, or_
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import AlertLog, DealOverride, Listing, Refiner, Source, User
from app.schemas import DealOverrideRequest, DealWorkflowRequest
from app.security import get_current_user, log_audit
from app.services.alerts import dispatch_for_listing
from app.services.calculator import calculate_deal
from app.services.parser import normalize_carat

router = APIRouter(prefix="/api/deals", tags=["deals"])


def _serialize_listing(l: Listing, source_name: str, source_code: str, refiner_name: str | None = None) -> dict:
    return {
        "id": l.id,
        "source_id": l.source_id,
        "source_name": source_name,
        "source_code": source_code,
        "refiner_name": refiner_name,
        "external_listing_id": l.external_listing_id,
        "lot_number": l.lot_number,
        "seller_or_house": l.seller_or_house,
        "title": l.title,
        "description": l.description,
        "listing_url": l.listing_url,
        "image_url": l.image_url,
        "extra_images": json.loads(l.extra_images_json or "[]"),
        "category": l.category,
        "availability_status": l.availability_status,
        "native_currency": l.native_currency,
        "ask_price_native": l.ask_price_native,
        "shipping_native": l.shipping_native,
        "buyer_premium_native": l.buyer_premium_native,
        "taxes_native": l.taxes_native,
        "ask_price_gbp": l.ask_price_gbp,
        "shipping_gbp": l.shipping_gbp,
        "buyer_premium_gbp": l.buyer_premium_gbp,
        "taxes_gbp": l.taxes_gbp,
        "testing_refining_cost_gbp": l.testing_refining_cost_gbp,
        "other_costs_gbp": l.other_costs_gbp,
        "stated_carat": l.stated_carat,
        "fineness_mark": l.fineness_mark,
        "purity_fraction": l.purity_fraction,
        "gross_weight_g": l.gross_weight_g,
        "stone_deduction_g": l.stone_deduction_g,
        "net_gold_weight_g": l.net_gold_weight_g,
        "purity_evidence": l.purity_evidence,
        "weight_evidence": l.weight_evidence,
        "confidence_status": l.confidence_status,
        "confidence_score": l.confidence_score,
        "is_plated_suspect": l.is_plated_suspect,
        "plated_flags": json.loads(l.plated_flags_json or "[]"),
        "has_non_gold_components": l.has_non_gold_components,
        "non_gold_flags": json.loads(l.non_gold_flags_json or "[]"),
        "review_reasons": json.loads(l.review_reasons_json or "[]"),
        "fine_gold_grams": l.fine_gold_grams,
        "melt_value_gbp": l.melt_value_gbp,
        "refiner_id": l.refiner_id,
        "refiner_payout_pct": l.refiner_payout_pct,
        "estimated_payout_gbp": l.estimated_payout_gbp,
        "total_cost_gbp": l.total_cost_gbp,
        "estimated_profit_gbp": l.estimated_profit_gbp,
        "margin_pct": l.margin_pct,
        "workflow_status": l.workflow_status,
        "is_manually_overridden": l.is_manually_overridden,
        "staff_notes": l.staff_notes,
        "purchased_price_gbp": l.purchased_price_gbp,
        "alert_sent": l.alert_sent,
        "first_seen_at": l.first_seen_at.isoformat(),
        "last_seen_at": l.last_seen_at.isoformat(),
    }


@router.get("")
def list_deals(
    q: str = Query(default=""),
    source_id: int | None = Query(default=None),
    carat: str = Query(default=""),
    confidence: str = Query(default=""),
    workflow: str = Query(default=""),
    availability: str = Query(default=""),
    hide_plated: bool = Query(default=False),
    min_profit: float | None = Query(default=None),
    sort: str = Query(default="profit_desc"),
    page: int = Query(default=1, ge=1),
    page_size: int = Query(default=25, ge=1, le=200),
    user: User = Depends(get_current_user),
    db: Session = Depends(get_db),
):
    query = (
        db.query(Listing, Source.name, Source.code, Refiner.name)
        .join(Source, Source.id == Listing.source_id)
        .outerjoin(Refiner, Refiner.id == Listing.refiner_id)
    )

    if q.strip():
        like = f"%{q.strip()}%"
        query = query.filter(
            or_(
                Listing.title.ilike(like),
                Listing.description.ilike(like),
                Listing.external_listing_id.ilike(like),
                Listing.seller_or_house.ilike(like),
            )
        )
    if source_id:
        query = query.filter(Listing.source_id == source_id)
    if carat:
        query = query.filter(Listing.stated_carat == carat)
    if confidence:
        query = query.filter(Listing.confidence_status == confidence)
    if workflow:
        query = query.filter(Listing.workflow_status == workflow)
    if availability:
        query = query.filter(Listing.availability_status == availability)
    if hide_plated:
        query = query.filter(Listing.is_plated_suspect.is_(False))
    if min_profit is not None:
        query = query.filter(Listing.estimated_profit_gbp >= min_profit)

    if sort == "margin_desc":
        query = query.order_by(Listing.is_plated_suspect.asc(), desc(Listing.margin_pct).nulls_last())
    elif sort == "newest":
        query = query.order_by(desc(Listing.first_seen_at))
    elif sort == "price_asc":
        query = query.order_by(asc(Listing.ask_price_gbp))
    else:
        query = query.order_by(Listing.is_plated_suspect.asc(), desc(Listing.estimated_profit_gbp).nulls_last())

    total = query.count()
    total_pages = max(1, (total + page_size - 1) // page_size)
    current_page = min(page, total_pages)
    rows = query.offset((current_page - 1) * page_size).limit(page_size).all()
    deals = [_serialize_listing(l, sname, scode, rname) for l, sname, scode, rname in rows]
    return {
        "ok": True,
        "deals": deals,
        "pagination": {
            "page": current_page,
            "page_size": page_size,
            "total": total,
            "total_pages": total_pages,
            "has_prev": current_page > 1,
            "has_next": current_page < total_pages,
        },
    }


@router.get("/{deal_id}")
def get_deal(deal_id: int, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    row = (
        db.query(Listing, Source.name, Source.code, Refiner.name)
        .join(Source, Source.id == Listing.source_id)
        .outerjoin(Refiner, Refiner.id == Listing.refiner_id)
        .filter(Listing.id == deal_id)
        .first()
    )
    if not row:
        raise HTTPException(status_code=404, detail="Listing not found.")
    l, sname, scode, rname = row

    overrides = (
        db.query(DealOverride, User.name, User.email)
        .join(User, User.id == DealOverride.user_id)
        .filter(DealOverride.listing_id == deal_id)
        .order_by(DealOverride.created_at.desc())
        .all()
    )
    alerts = db.query(AlertLog).filter(AlertLog.listing_id == deal_id).order_by(AlertLog.created_at.desc()).all()

    return {
        "ok": True,
        "deal": _serialize_listing(l, sname, scode, rname),
        "overrides": [
            {
                "id": o.id,
                "user_name": uname,
                "user_email": uemail,
                "field_changes_json": o.field_changes_json,
                "reason": o.reason,
                "created_at": o.created_at.isoformat(),
            }
            for o, uname, uemail in overrides
        ],
        "alerts": [
            {
                "id": a.id,
                "channel": a.channel,
                "delivery_status": a.delivery_status,
                "provider_response": a.provider_response,
                "created_at": a.created_at.isoformat(),
            }
            for a in alerts
        ],
    }


@router.post("/{deal_id}/override")
def override_deal(deal_id: int, payload: DealOverrideRequest, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    row = db.get(Listing, deal_id)
    if not row:
        raise HTTPException(status_code=404, detail="Listing not found.")

    changes: dict = {}
    if payload.stated_carat:
        norm = normalize_carat(payload.stated_carat)
        if norm:
            if norm[0] != row.stated_carat:
                changes["stated_carat"] = [row.stated_carat, norm[0]]
            row.stated_carat, row.fineness_mark, row.purity_fraction = norm

    gross_w = payload.gross_weight_g if payload.gross_weight_g is not None else row.gross_weight_g
    stone_ded = max(0.0, payload.stone_deduction_g if payload.stone_deduction_g is not None else row.stone_deduction_g)
    net_w = (
        max(0.0, payload.net_gold_weight_g)
        if payload.net_gold_weight_g is not None
        else (max(0.0, round(gross_w - stone_ded, 3)) if gross_w is not None else None)
    )
    if net_w != row.net_gold_weight_g:
        changes["net_gold_weight_g"] = [row.net_gold_weight_g, net_w]

    row.gross_weight_g = gross_w
    row.stone_deduction_g = stone_ded
    row.net_gold_weight_g = net_w

    if payload.shipping_gbp is not None:
        row.shipping_gbp = payload.shipping_gbp
    if payload.buyer_premium_gbp is not None:
        row.buyer_premium_gbp = payload.buyer_premium_gbp
    if payload.taxes_gbp is not None:
        row.taxes_gbp = payload.taxes_gbp
    if payload.testing_refining_cost_gbp is not None:
        row.testing_refining_cost_gbp = payload.testing_refining_cost_gbp
    if payload.other_costs_gbp is not None:
        row.other_costs_gbp = payload.other_costs_gbp
    if payload.is_plated_suspect is not None:
        if payload.is_plated_suspect != row.is_plated_suspect:
            changes["is_plated_suspect"] = [row.is_plated_suspect, payload.is_plated_suspect]
        row.is_plated_suspect = payload.is_plated_suspect

    conf = payload.confidence_status if payload.confidence_status in ("explicit", "parsed", "ai_inferred", "manual_review") else "explicit"
    if conf != row.confidence_status:
        changes["confidence_status"] = [row.confidence_status, conf]
    row.confidence_status = conf
    row.confidence_score = 100 if conf == "explicit" else 75
    if payload.staff_notes is not None:
        row.staff_notes = payload.staff_notes

    calc = calculate_deal(
        db,
        {
            "ask_price_gbp": row.ask_price_gbp,
            "shipping_gbp": row.shipping_gbp,
            "buyer_premium_gbp": row.buyer_premium_gbp,
            "taxes_gbp": row.taxes_gbp,
            "testing_refining_cost_gbp": row.testing_refining_cost_gbp,
            "other_costs_gbp": row.other_costs_gbp,
            "stated_carat": row.stated_carat,
            "purity_fraction": row.purity_fraction,
            "net_gold_weight_g": row.net_gold_weight_g,
            "is_plated_suspect": row.is_plated_suspect,
            "refiner_id": payload.refiner_id or row.refiner_id,
        },
    )
    row.fine_gold_grams = calc["fine_gold_grams"]
    row.melt_value_gbp = calc["melt_value_gbp"]
    row.refiner_id = calc["refiner_id"]
    row.refiner_payout_pct = calc["refiner_payout_pct"]
    row.estimated_payout_gbp = calc["estimated_payout_gbp"]
    row.total_cost_gbp = calc["total_cost_gbp"]
    row.estimated_profit_gbp = calc["estimated_profit_gbp"]
    row.margin_pct = calc["margin_pct"]
    row.rate_snapshot_id = calc["rate_snapshot_id"]
    row.is_manually_overridden = True
    row.last_checked_at = datetime.now(timezone.utc)

    db.add(DealOverride(
        listing_id=row.id,
        user_id=user.id,
        field_changes_json=json.dumps(changes or {"reverified": True}),
        reason=payload.reason,
    ))
    db.commit()

    log_audit(db, "deal_manual_override", "listing", row.id, {"changes": changes, "reason": payload.reason}, user=user, request=request)
    return get_deal(deal_id, user=user, db=db)


@router.post("/{deal_id}/workflow")
def update_workflow(deal_id: int, payload: DealWorkflowRequest, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    row = db.get(Listing, deal_id)
    if not row:
        raise HTTPException(status_code=404, detail="Listing not found.")
    if payload.workflow_status not in ("new", "watchlist", "verified", "dismissed", "purchased"):
        raise HTTPException(status_code=422, detail="Invalid workflow status.")

    prev = row.workflow_status
    row.workflow_status = payload.workflow_status
    if payload.purchased_price_gbp is not None:
        row.purchased_price_gbp = payload.purchased_price_gbp
    if payload.workflow_status == "purchased" and row.purchased_at is None:
        row.purchased_at = datetime.now(timezone.utc)
    if payload.staff_notes is not None:
        row.staff_notes = payload.staff_notes
    db.commit()

    log_audit(db, "deal_workflow_updated", "listing", row.id, {"from": prev, "to": row.workflow_status}, user=user, request=request)
    return {"ok": True, "workflow_status": row.workflow_status}


@router.post("/{deal_id}/alert-test")
def send_deal_alert(deal_id: int, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    row = db.get(Listing, deal_id)
    if not row:
        raise HTTPException(status_code=404, detail="Listing not found.")
    src = db.get(Source, row.source_id)
    res = dispatch_for_listing(db, row, src.name if src else "Marketplace", force_test=True)
    log_audit(db, "deal_alert_triggered", "listing", row.id, res, user=user, request=request)
    return {"ok": True, "dispatch": res}
