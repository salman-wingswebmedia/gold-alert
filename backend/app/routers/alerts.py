from __future__ import annotations

from fastapi import APIRouter, Depends, Request
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import AlertLog, Listing, Source, SystemSetting, User
from app.schemas import IntegrationsSaveRequest
from app.security import decrypt_secret, get_current_user, log_audit, mask_secret, require_admin, set_setting, verify_password
from app.services.alerts import dispatch_for_listing, send_telegram_test
from app.services.calculator import meets_alert_threshold

router = APIRouter(tags=["alerts"])

PLAIN_KEYS = {
    "metals_provider", "pricing_refresh_seconds", "ebay_environment",
    "telegram_enabled", "telegram_chat_id",
    "openai_enrichment_enabled", "openai_model",
}
SECRET_KEYS = {
    "metalpriceapi_key", "goldapi_key", "exchangerate_api_key",
    "ebay_client_id", "ebay_client_secret", "telegram_bot_token", "openai_api_key",
}


@router.get("/api/alerts")
def alerts_index(user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    rows = (
        db.query(AlertLog, Listing.title, Listing.listing_url)
        .outerjoin(Listing, Listing.id == AlertLog.listing_id)
        .order_by(AlertLog.created_at.desc())
        .limit(80)
        .all()
    )
    settings_view = {}
    if user.role == "admin":
        for s in db.query(SystemSetting).all():
            val = mask_secret(decrypt_secret(s.setting_value)) if s.is_secret else s.setting_value
            if s.value_type == "boolean" and not s.is_secret:
                val = (s.setting_value or "").lower() in ("1", "true", "yes")
            elif s.value_type == "number" and not s.is_secret and s.setting_value:
                val = float(s.setting_value)
            settings_view[s.setting_key] = {
                "value": val,
                "configured": bool(s.setting_value),
                "is_secret": s.is_secret,
            }

    return {
        "ok": True,
        "logs": [
            {
                "id": a.id,
                "listing_id": a.listing_id,
                "listing_title": ltitle,
                "listing_url": lurl,
                "channel": a.channel,
                "recipient": a.recipient,
                "message_text": a.message_text,
                "profit_gbp_at_alert": a.profit_gbp_at_alert,
                "margin_pct_at_alert": a.margin_pct_at_alert,
                "delivery_status": a.delivery_status,
                "provider_response": a.provider_response,
                "created_at": a.created_at.isoformat(),
            }
            for a, ltitle, lurl in rows
        ],
        "settings": settings_view,
    }


@router.post("/api/alerts/test-telegram")
def test_telegram(request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    res = send_telegram_test(db)
    log_audit(db, "telegram_test_sent", "alert_logs", None, res, user=admin, request=request)
    return res


@router.post("/api/alerts/dispatch-pending")
def dispatch_pending_alerts(request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    """Dispatch real Telegram alerts for qualifying active deals that haven't received a live 'sent' alert yet."""
    listings = (
        db.query(Listing, Source.name)
        .join(Source, Source.id == Listing.source_id)
        .filter(Listing.availability_status == "active", Listing.workflow_status != "dismissed")
        .order_by(Listing.estimated_profit_gbp.desc().nulls_last())
        .all()
    )
    sent = 0
    failed = 0
    skipped = 0
    errors: list[str] = []

    for listing, source_name in listings:
        if not meets_alert_threshold(db, listing):
            continue
        already_real_sent = (
            db.query(AlertLog)
            .filter(AlertLog.listing_id == listing.id, AlertLog.delivery_status == "sent")
            .count()
            > 0
        )
        if already_real_sent:
            skipped += 1
            continue

        res = dispatch_for_listing(db, listing, source_name, force_test=True)
        if res.get("status") == "sent":
            listing.alert_sent = True
            sent += 1
        elif res.get("status") == "failed":
            failed += 1
            if res.get("response"):
                errors.append(str(res["response"]))
        else:
            skipped += 1

    db.commit()
    summary = {"ok": failed == 0, "sent": sent, "failed": failed, "skipped": skipped, "errors": errors[:3]}
    log_audit(db, "pending_alerts_dispatched", "alert_logs", None, summary, user=admin, request=request)
    return summary


@router.post("/api/settings/integrations")
def save_integrations(payload: IntegrationsSaveRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    updated: list[str] = []
    for k, v in payload.data.items():
        if k in PLAIN_KEYS:
            set_setting(db, k, v, admin.id)
            updated.append(k)
        elif k in SECRET_KEYS:
            s_val = str(v or "").strip()
            if payload.data.get(f"clear_{k}"):
                set_setting(db, k, "", admin.id, is_secret=True)
                updated.append(f"{k} (cleared)")
            elif s_val and "•••" not in s_val:
                if verify_password(s_val, admin.password_hash):
                    from fastapi import HTTPException
                    raise HTTPException(status_code=422, detail=f"Browser password autofill detected in '{k}'. Please enter the real API key.")
                set_setting(db, k, s_val, admin.id, is_secret=True)
                updated.append(k)
    log_audit(db, "integration_settings_updated", "system_settings", None, {"keys": updated}, user=admin, request=request)
    return {"ok": True, "updated": updated}
