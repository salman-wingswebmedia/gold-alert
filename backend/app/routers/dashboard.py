from __future__ import annotations

from datetime import datetime, timezone
from fastapi import APIRouter, Depends
from sqlalchemy import func
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import AlertLog, Listing, Source, User
from app.security import get_current_user, get_setting
from app.services.pricing import fetch_and_store_rates, latest_rate, rate_history, serialize_rate

router = APIRouter(prefix="/api/dashboard", tags=["dashboard"])


@router.get("/overview")
def overview(user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    rate = latest_rate(db) or fetch_and_store_rates(db, "simulator")
    rate_data = serialize_rate(rate)

    min_profit = float(get_setting(db, "min_profit_gbp", 50.0))
    min_margin = float(get_setting(db, "min_margin_pct", 20.0))
    refresh_seconds = int(get_setting(db, "pricing_refresh_seconds", 300))

    today_start = datetime.now(timezone.utc).replace(hour=0, minute=0, second=0, microsecond=0)

    active_deals = db.query(Listing).filter(Listing.availability_status == "active", Listing.workflow_status != "dismissed").count()
    qualifying_deals = (
        db.query(Listing)
        .filter(
            Listing.availability_status == "active",
            Listing.is_plated_suspect.is_(False),
            Listing.confidence_status != "manual_review",
            Listing.estimated_profit_gbp >= min_profit,
            Listing.margin_pct >= min_margin,
        )
        .count()
    )
    manual_review_count = (
        db.query(Listing)
        .filter(Listing.confidence_status == "manual_review", ~Listing.workflow_status.in_(["dismissed", "purchased"]))
        .count()
    )
    watchlist_count = db.query(Listing).filter(Listing.workflow_status == "watchlist").count()
    alerts_today = (
        db.query(AlertLog)
        .filter(AlertLog.created_at >= today_start, AlertLog.delivery_status.in_(["sent", "simulated"]))
        .count()
    )
    enabled_sources = db.query(Source).filter(Source.is_enabled.is_(True)).count()
    pipeline_profit = (
        db.query(func.coalesce(func.sum(Listing.estimated_profit_gbp), 0.0))
        .filter(
            Listing.availability_status == "active",
            Listing.is_plated_suspect.is_(False),
            Listing.estimated_profit_gbp > 0,
            Listing.workflow_status != "dismissed",
        )
        .scalar()
        or 0.0
    )

    top_rows = (
        db.query(Listing, Source.name, Source.code)
        .join(Source, Source.id == Listing.source_id)
        .filter(
            Listing.availability_status == "active",
            Listing.is_plated_suspect.is_(False),
            Listing.workflow_status != "dismissed",
            Listing.estimated_profit_gbp.isnot(None),
        )
        .order_by(Listing.estimated_profit_gbp.desc())
        .limit(6)
        .all()
    )

    top_deals = []
    for l, src_name, src_code in top_rows:
        top_deals.append({
            "id": l.id,
            "external_listing_id": l.external_listing_id,
            "source_name": src_name,
            "source_code": src_code,
            "seller_or_house": l.seller_or_house,
            "title": l.title,
            "listing_url": l.listing_url,
            "image_url": l.image_url,
            "native_currency": l.native_currency,
            "ask_price_native": l.ask_price_native,
            "ask_price_gbp": l.ask_price_gbp,
            "total_cost_gbp": l.total_cost_gbp,
            "stated_carat": l.stated_carat,
            "fineness_mark": l.fineness_mark,
            "net_gold_weight_g": l.net_gold_weight_g,
            "melt_value_gbp": l.melt_value_gbp,
            "refiner_payout_pct": l.refiner_payout_pct,
            "estimated_payout_gbp": l.estimated_payout_gbp,
            "estimated_profit_gbp": l.estimated_profit_gbp,
            "margin_pct": l.margin_pct,
            "confidence_status": l.confidence_status,
            "confidence_score": l.confidence_score,
            "is_plated_suspect": l.is_plated_suspect,
            "has_non_gold_components": l.has_non_gold_components,
            "is_manually_overridden": l.is_manually_overridden,
            "workflow_status": l.workflow_status,
        })

    recent_alerts_rows = (
        db.query(AlertLog, Listing.title)
        .outerjoin(Listing, Listing.id == AlertLog.listing_id)
        .order_by(AlertLog.created_at.desc())
        .limit(6)
        .all()
    )
    recent_alerts = [
        {
            "id": a.id,
            "channel": a.channel,
            "recipient": a.recipient,
            "listing_title": ltitle,
            "profit_gbp_at_alert": a.profit_gbp_at_alert,
            "margin_pct_at_alert": a.margin_pct_at_alert,
            "delivery_status": a.delivery_status,
            "provider_response": a.provider_response,
            "created_at": a.created_at.isoformat(),
        }
        for a, ltitle in recent_alerts_rows
    ]

    return {
        "ok": True,
        "rate": rate_data,
        "kpis": {
            "active_deals": active_deals,
            "qualifying_deals": qualifying_deals,
            "manual_review_count": manual_review_count,
            "watchlist_count": watchlist_count,
            "alerts_today": alerts_today,
            "enabled_sources": enabled_sources,
            "pipeline_profit_gbp": round(float(pipeline_profit), 2),
        },
        "top_deals": top_deals,
        "history": rate_history(db, 168, 60),
        "recent_alerts": recent_alerts,
        "thresholds": {
            "min_profit_gbp": min_profit,
            "min_margin_pct": min_margin,
            "refresh_seconds": refresh_seconds,
        },
    }
