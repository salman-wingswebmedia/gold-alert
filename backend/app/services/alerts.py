from __future__ import annotations

import html
import re
from datetime import datetime, timezone
import httpx
from sqlalchemy.orm import Session

from app.models import AlertLog, Listing
from app.security import get_setting
from app.services.deduplication import has_duplicate_alert


def format_telegram_html(listing: Listing, source_name: str) -> str:
    profit = f"{listing.estimated_profit_gbp or 0:,.2f}"
    margin = f"{listing.margin_pct or 0:,.1f}"
    payout = f"{listing.estimated_payout_gbp or 0:,.2f}"
    ask_gbp = f"{listing.ask_price_gbp:,.2f}"
    ship_gbp = f"{listing.shipping_gbp:,.2f}"
    prem_gbp = f"{listing.buyer_premium_gbp:,.2f}"
    weight = f"{listing.net_gold_weight_g:.2f}g" if listing.net_gold_weight_g is not None else "Unknown"
    carat = listing.stated_carat or "Unverified"
    conf = (listing.confidence_status or "manual_review").upper()
    url = listing.listing_url or "N/A"

    flags = []
    if listing.is_plated_suspect:
        flags.append("PLATED/FILLED RISK")
    if listing.has_non_gold_components:
        flags.append("GEMSTONE/NON-GOLD COMPONENT")
    if not flags:
        flags.append("No automated risk flags")

    prem_note = f" + Buyer Prem £{prem_gbp}" if listing.buyer_premium_gbp > 0 else ""

    return "\n".join([
        f"<b>YOURGOLD2CASH ARBITRAGE ALERT (+£{profit} | {margin}%)</b>",
        "",
        f"<b>Item:</b> {html.escape(listing.title)}",
        f"<b>Source:</b> {html.escape(source_name)}",
        f"<b>Stated Purity:</b> {html.escape(carat)} | <b>Net Weight:</b> {weight}",
        f"<b>Ask:</b> £{ask_gbp} + Shipping £{ship_gbp}{prem_note}",
        f"<b>Est. Refiner Payout:</b> £{payout}",
        f"<b>Est. Net Profit:</b> £{profit} ({margin}% margin)",
        f"<b>Confidence:</b> {conf} | <b>Flags:</b> {html.escape(', '.join(flags))}",
        f"<b>Link:</b> {html.escape(url)}",
        "",
        "<i>Decision-support alert only. Verify listing, seller terms &amp; physical fineness before buying.</i>",
    ])


def _send_telegram_api(bot_token: str, chat_id: str, html_text: str) -> str:
    with httpx.Client(timeout=10.0) as client:
        r = client.post(
            f"https://api.telegram.org/bot{bot_token}/sendMessage",
            json={"chat_id": chat_id, "text": html_text, "parse_mode": "HTML", "disable_web_page_preview": False},
        )
        data = r.json()
    if r.status_code >= 400 or not data.get("ok"):
        raise RuntimeError(data.get("description") or f"Telegram HTTP {r.status_code}")
    return f"Message ID {data.get('result', {}).get('message_id', 'ok')}"


def dispatch_for_listing(db: Session, listing: Listing, source_name: str, force_test: bool = False) -> dict:
    if not force_test and has_duplicate_alert(db, listing.dedup_hash, listing.id):
        return {"ok": False, "status": "skipped", "reason": "Duplicate deal already alerted"}

    msg_html = format_telegram_html(listing, source_name)
    msg_plain = re.sub(r"<[^>]+>", "", msg_html)

    tg_token = str(get_setting(db, "telegram_bot_token", "") or "").strip()
    tg_chat = str(get_setting(db, "telegram_chat_id", "") or "").strip()
    tg_enabled = bool(get_setting(db, "telegram_enabled", True))

    status = "simulated"
    resp_text = "Demo/Simulator mode (Telegram Bot Token & Chat ID not yet configured)"
    recipient = tg_chat or "simulator-channel"

    if tg_enabled and tg_token and tg_chat:
        try:
            resp_text = _send_telegram_api(tg_token, tg_chat, msg_html)
            status = "sent"
        except Exception as exc:
            status = "failed"
            resp_text = str(exc)

    log_entry = AlertLog(
        listing_id=listing.id,
        channel="telegram",
        recipient=recipient,
        message_text=msg_plain,
        profit_gbp_at_alert=listing.estimated_profit_gbp,
        margin_pct_at_alert=listing.margin_pct,
        delivery_status=status,
        provider_response=resp_text,
    )
    db.add(log_entry)

    if not force_test and status in ("sent", "simulated"):
        listing.alert_sent = True
        listing.alert_sent_at = datetime.now(timezone.utc)

    db.commit()
    return {"ok": status != "failed", "status": status, "response": resp_text}


def send_telegram_test(db: Session) -> dict:
    tg_token = str(get_setting(db, "telegram_bot_token", "") or "").strip()
    tg_chat = str(get_setting(db, "telegram_chat_id", "") or "").strip()
    now_str = datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC")
    msg_html = f"<b>YourGold2Cash • The Gold Exchange Test Alert</b>\nTelegram Bot integration operational.\nTimestamp: {now_str}"

    status = "simulated"
    resp_text = "Simulated test alert logged (enter Bot Token & Chat ID to dispatch to live Telegram)."
    if tg_token and tg_chat:
        try:
            resp_text = _send_telegram_api(tg_token, tg_chat, msg_html)
            status = "sent"
        except Exception as exc:
            status = "failed"
            resp_text = str(exc)

    db.add(
        AlertLog(
            listing_id=None,
            channel="test",
            recipient=tg_chat or "simulator-test",
            message_text=re.sub(r"<[^>]+>", "", msg_html),
            delivery_status=status,
            provider_response=resp_text,
        )
    )
    db.commit()
    return {"ok": status != "failed", "status": status, "message": resp_text}
