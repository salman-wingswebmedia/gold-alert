from __future__ import annotations

import json
import time
from datetime import datetime, timezone
from sqlalchemy.orm import Session

from app.models import Listing, ScraperRun, Source
from app.security import sanitize_url
from app.services.alerts import dispatch_for_listing
from app.services.calculator import calculate_deal, meets_alert_threshold
from app.services.connectors.ebay import fetch_ebay_listings
from app.services.connectors.playwright_scraper import run_playwright_collection
from app.services.deduplication import compute_dedup_hash
from app.services.parser import parse_listing
from app.services.pricing import refresh_if_stale


def _sanitize_img(url: str | None) -> str | None:
    if not url or not url.strip():
        return None
    u = url.strip()
    if u.startswith("/icons/"):
        return u
    return sanitize_url(u)


def ingest_batch(db: Session, source: Source, raw_listings: list[dict]) -> dict:
    rate = refresh_if_stale(db)
    created = 0
    updated = 0
    alerted = 0

    for raw in raw_listings:
        ext_id = str(raw.get("external_listing_id") or "").strip()
        if not ext_id:
            continue

        existing = db.query(Listing).filter(Listing.source_id == source.id, Listing.external_listing_id == ext_id).first()

        ask_nat = round(float(raw.get("ask_price_native") or 0.0), 2)
        ship_nat = round(float(raw.get("shipping_native") or 0.0), 2)
        prem_nat = round(float(raw["buyer_premium_native"]), 2) if raw.get("buyer_premium_native") is not None else round(ask_nat * (source.default_buyer_premium_pct / 100.0), 2)
        tax_nat = round(float(raw["taxes_native"]), 2) if raw.get("taxes_native") is not None else round(prem_nat * (source.default_tax_pct / 100.0), 2)
        curr = str(raw.get("native_currency") or "GBP").upper()
        now = datetime.now(timezone.utc)

        if existing and existing.is_manually_overridden:
            calc = calculate_deal(
                db,
                {
                    "native_currency": curr,
                    "ask_price_native": ask_nat,
                    "shipping_native": ship_nat,
                    "buyer_premium_native": prem_nat,
                    "taxes_native": tax_nat,
                    "testing_refining_cost_gbp": existing.testing_refining_cost_gbp,
                    "other_costs_gbp": existing.other_costs_gbp,
                    "stated_carat": existing.stated_carat,
                    "purity_fraction": existing.purity_fraction,
                    "net_gold_weight_g": existing.net_gold_weight_g,
                    "is_plated_suspect": existing.is_plated_suspect,
                    "refiner_id": existing.refiner_id,
                    "refiner_payout_pct": existing.refiner_payout_pct,
                },
                rate,
            )
            existing.availability_status = raw.get("availability_status") or "active"
            existing.ask_price_native = ask_nat
            existing.shipping_native = ship_nat
            existing.buyer_premium_native = prem_nat
            existing.taxes_native = tax_nat
            existing.ask_price_gbp = calc["ask_price_gbp"]
            existing.shipping_gbp = calc["shipping_gbp"]
            existing.buyer_premium_gbp = calc["buyer_premium_gbp"]
            existing.taxes_gbp = calc["taxes_gbp"]
            existing.fine_gold_grams = calc["fine_gold_grams"]
            existing.melt_value_gbp = calc["melt_value_gbp"]
            existing.estimated_payout_gbp = calc["estimated_payout_gbp"]
            existing.total_cost_gbp = calc["total_cost_gbp"]
            existing.estimated_profit_gbp = calc["estimated_profit_gbp"]
            existing.margin_pct = calc["margin_pct"]
            existing.rate_snapshot_id = calc["rate_snapshot_id"]
            existing.last_seen_at = now
            existing.last_checked_at = now
            db.commit()
            updated += 1
            continue

        parsed = parse_listing(raw, db)
        calc = calculate_deal(
            db,
            {
                "native_currency": curr,
                "ask_price_native": ask_nat,
                "shipping_native": ship_nat,
                "buyer_premium_native": prem_nat,
                "taxes_native": tax_nat,
                "stated_carat": parsed["stated_carat"],
                "purity_fraction": parsed["purity_fraction"],
                "net_gold_weight_g": parsed["net_gold_weight_g"],
                "is_plated_suspect": parsed["is_plated_suspect"],
            },
            rate,
        )

        dedup_hash = compute_dedup_hash(
            str(raw.get("title") or ""),
            raw.get("seller_or_house"),
            ask_nat,
            parsed["stated_carat"],
            parsed["net_gold_weight_g"],
        )

        listing_url = sanitize_url(raw.get("listing_url"))
        image_url = _sanitize_img(raw.get("image_url"))

        if existing:
            row = existing
            already_alerted = existing.alert_sent
            updated += 1
        else:
            row = Listing(source_id=source.id, external_listing_id=ext_id, first_seen_at=now)
            db.add(row)
            already_alerted = False
            created += 1

        row.lot_number = raw.get("lot_number")
        row.dedup_hash = dedup_hash
        row.seller_or_house = raw.get("seller_or_house")
        row.title = str(raw.get("title") or "")[:500]
        row.description = raw.get("description")
        row.listing_url = listing_url
        row.image_url = image_url
        row.extra_images_json = json.dumps(raw["extra_images"]) if raw.get("extra_images") else None
        row.category = raw.get("category")
        row.availability_status = raw.get("availability_status") or "active"
        row.auction_end_time = raw.get("auction_end_time")
        row.native_currency = curr
        row.ask_price_native = ask_nat
        row.shipping_native = ship_nat
        row.buyer_premium_native = prem_nat
        row.taxes_native = tax_nat
        row.ask_price_gbp = calc["ask_price_gbp"]
        row.shipping_gbp = calc["shipping_gbp"]
        row.buyer_premium_gbp = calc["buyer_premium_gbp"]
        row.taxes_gbp = calc["taxes_gbp"]
        row.testing_refining_cost_gbp = calc["testing_refining_cost_gbp"]
        row.other_costs_gbp = calc["other_costs_gbp"]
        row.stated_carat = parsed["stated_carat"]
        row.fineness_mark = parsed["fineness_mark"]
        row.purity_fraction = parsed["purity_fraction"]
        row.gross_weight_g = parsed["gross_weight_g"]
        row.stone_deduction_g = parsed["stone_deduction_g"]
        row.net_gold_weight_g = parsed["net_gold_weight_g"]
        row.purity_evidence = parsed["purity_evidence"]
        row.weight_evidence = parsed["weight_evidence"]
        row.confidence_status = parsed["confidence_status"]
        row.confidence_score = parsed["confidence_score"]
        row.is_plated_suspect = parsed["is_plated_suspect"]
        row.plated_flags_json = json.dumps(parsed["plated_flags"])
        row.has_non_gold_components = parsed["has_non_gold_components"]
        row.non_gold_flags_json = json.dumps(parsed["non_gold_flags"])
        row.review_reasons_json = json.dumps(parsed["review_reasons"])
        row.fine_gold_grams = calc["fine_gold_grams"]
        row.melt_value_gbp = calc["melt_value_gbp"]
        row.refiner_id = calc["refiner_id"]
        row.refiner_payout_pct = calc["refiner_payout_pct"]
        row.estimated_payout_gbp = calc["estimated_payout_gbp"]
        row.total_cost_gbp = calc["total_cost_gbp"]
        row.estimated_profit_gbp = calc["estimated_profit_gbp"]
        row.margin_pct = calc["margin_pct"]
        row.rate_snapshot_id = calc["rate_snapshot_id"]
        row.last_seen_at = now
        row.last_checked_at = now
        db.commit()
        db.refresh(row)

        if not already_alerted and meets_alert_threshold(db, row):
            res = dispatch_for_listing(db, row, source.name, force_test=False)
            if res.get("ok") and res.get("status") != "skipped":
                alerted += 1

    source.listings_total = db.query(Listing).filter(Listing.source_id == source.id).count()
    db.commit()
    return {"fetched": len(raw_listings), "created": created, "updated": updated, "alerts": alerted}


def run_single_source(db: Session, source: Source, user_id: int | None = None, run_type: str = "manual") -> dict:
    t0 = time.perf_counter()
    run_row = ScraperRun(source_id=source.id, run_type=run_type, triggered_by=user_id, status="running")
    db.add(run_row)
    db.commit()
    db.refresh(run_row)

    # Compliance Gatekeeper: block scraping on unapproved/terms-restricted sites
    if source.permission_status in ("restricted_by_terms", "pending_approval") or source.integration_type == "candidate_restricted":
        msg = f"Blocked by compliance policy: {source.compliance_notes or 'Automated collection not authorised.'}"
        run_row.status = "blocked"
        run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
        run_row.error_message = msg
        run_row.finished_at = datetime.now(timezone.utc)
        source.last_run_at = run_row.finished_at
        source.last_status = "blocked"
        source.last_error = msg
        db.commit()
        return {"source": source.name, "status": "blocked", "error": msg}

    try:
        if source.code in ("ebay_uk", "ebay_us"):
            mp = "EBAY_GB" if source.code == "ebay_uk" else "EBAY_US"
            terms = json.loads(source.search_terms_json or "[]")
            res = fetch_ebay_listings(db, source.code, mp, terms)
            stats = ingest_batch(db, source, res["listings"])
            warns = res.get("warnings") or []
            status = "success" if res["mode"] == "simulator" or not warns else "warning"
            run_row.run_type = "simulator" if res["mode"] == "simulator" else run_type
            run_row.status = status
            run_row.listings_fetched = stats["fetched"]
            run_row.listings_created = stats["created"]
            run_row.listings_updated = stats["updated"]
            run_row.alerts_triggered = stats["alerts"]
            run_row.rate_limit_remaining = res.get("rate_limit_remaining")
            run_row.error_message = "; ".join(warns) if warns else None
            run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
            run_row.finished_at = datetime.now(timezone.utc)
            source.last_run_at = run_row.finished_at
            source.last_status = status
            source.last_error = run_row.error_message
            db.commit()
            return {"source": source.name, "mode": res["mode"], "status": status, "stats": stats, "warnings": warns}

        if source.integration_type == "playwright_authorized":
            target_url = source.website_url if source.website_url.startswith("http") and "localhost" not in source.website_url else None
            res = run_playwright_collection(
                source.name,
                target_url=target_url,
                use_demo_catalog=not bool(target_url),
                buyer_premium_pct=source.default_buyer_premium_pct,
                tax_pct=source.default_tax_pct,
            )
            if res["status"] == "blocked":
                run_row.status = "blocked"
                run_row.error_message = "; ".join(res["warnings"])
                run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
                run_row.finished_at = datetime.now(timezone.utc)
                source.last_run_at = run_row.finished_at
                source.last_status = "blocked"
                source.last_error = run_row.error_message
                db.commit()
                return {"source": source.name, "status": "blocked", "error": run_row.error_message}

            stats = ingest_batch(db, source, res["listings"])
            warns = res.get("warnings") or []
            run_row.run_type = "playwright"
            run_row.status = "success"
            run_row.listings_fetched = stats["fetched"]
            run_row.listings_created = stats["created"]
            run_row.listings_updated = stats["updated"]
            run_row.alerts_triggered = stats["alerts"]
            run_row.error_message = "; ".join(warns) if warns else None
            run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
            run_row.finished_at = datetime.now(timezone.utc)
            source.last_run_at = run_row.finished_at
            source.last_status = "success"
            source.last_error = run_row.error_message
            db.commit()
            return {"source": source.name, "mode": "playwright", "status": "success", "stats": stats, "warnings": warns}

        msg = 'Ready for Partner JSON/CSV Feed upload via "Import Partner Feed".'
        run_row.status = "warning"
        run_row.error_message = msg
        run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
        run_row.finished_at = datetime.now(timezone.utc)
        source.last_run_at = run_row.finished_at
        source.last_status = "warning"
        source.last_error = msg
        db.commit()
        return {"source": source.name, "status": "warning", "message": msg}
    except Exception as exc:
        run_row.status = "error"
        run_row.error_message = str(exc)
        run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
        run_row.finished_at = datetime.now(timezone.utc)
        source.last_run_at = run_row.finished_at
        source.last_status = "error"
        source.last_error = str(exc)
        db.commit()
        return {"source": source.name, "status": "error", "error": str(exc)}


def run_poll_cycle(db: Session, only_source_id: int | None = None, user_id: int | None = None, run_type: str = "manual") -> list[dict]:
    if only_source_id is not None:
        src = db.get(Source, only_source_id)
        return [run_single_source(db, src, user_id, run_type)] if src else []
    sources = db.query(Source).filter(Source.is_enabled.is_(True)).order_by(Source.id.asc()).all()
    return [run_single_source(db, s, user_id, run_type) for s in sources]
