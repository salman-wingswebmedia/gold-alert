from __future__ import annotations

import json
import time
from datetime import datetime, timezone
from fastapi import APIRouter, Depends, HTTPException, Request
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import ScraperRun, Source, User
from app.schemas import ImportFeedRequest, PlaywrightScrapeRequest, PollRequest, ToggleSourceRequest, UpdateSourceConfigRequest
from app.security import get_current_user, log_audit, require_admin
from app.services.connectors.partner_feed import parse_csv_feed, parse_json_feed
from app.services.connectors.pipeline import ingest_batch, run_poll_cycle
from app.services.connectors.playwright_scraper import run_playwright_collection

router = APIRouter(prefix="/api/sources", tags=["sources"])


@router.get("")
def sources_index(user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    sources = db.query(Source).order_by(Source.is_enabled.desc(), Source.id.asc()).all()
    runs = (
        db.query(ScraperRun, Source.name, User.name)
        .outerjoin(Source, Source.id == ScraperRun.source_id)
        .outerjoin(User, User.id == ScraperRun.triggered_by)
        .order_by(ScraperRun.started_at.desc())
        .limit(40)
        .all()
    )
    return {
        "ok": True,
        "sources": [
            {
                "id": s.id,
                "code": s.code,
                "name": s.name,
                "website_url": s.website_url,
                "country_site": s.country_site,
                "integration_type": s.integration_type,
                "permission_status": s.permission_status,
                "is_enabled": s.is_enabled,
                "search_terms": json.loads(s.search_terms_json or "[]"),
                "rate_limit_rpm": s.rate_limit_rpm,
                "default_buyer_premium_pct": s.default_buyer_premium_pct,
                "default_tax_pct": s.default_tax_pct,
                "compliance_notes": s.compliance_notes,
                "last_run_at": s.last_run_at.isoformat() if s.last_run_at else None,
                "last_status": s.last_status,
                "last_error": s.last_error,
                "listings_total": s.listings_total,
            }
            for s in sources
        ],
        "runs": [
            {
                "id": r.id,
                "source_id": r.source_id,
                "source_name": sname or "All",
                "user_name": uname or "Celery/System",
                "run_type": r.run_type,
                "status": r.status,
                "listings_fetched": r.listings_fetched,
                "listings_created": r.listings_created,
                "listings_updated": r.listings_updated,
                "alerts_triggered": r.alerts_triggered,
                "duration_ms": r.duration_ms,
                "error_message": r.error_message,
                "started_at": r.started_at.isoformat(),
                "finished_at": r.finished_at.isoformat() if r.finished_at else None,
            }
            for r, sname, uname in runs
        ],
    }


@router.post("/{source_id}/toggle")
def toggle_source(source_id: int, payload: ToggleSourceRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    src = db.get(Source, source_id)
    if not src:
        raise HTTPException(status_code=404, detail="Source not found.")
    if payload.is_enabled and src.permission_status == "restricted_by_terms":
        raise HTTPException(
            status_code=400,
            detail=f"Compliance Block: {src.name} terms prohibit automated collection without written consent. Use an approved Partner Feed instead.",
        )
    src.is_enabled = payload.is_enabled
    db.commit()
    log_audit(db, "source_toggled", "source", src.id, {"code": src.code, "is_enabled": src.is_enabled}, user=admin, request=request)
    return {"ok": True, "is_enabled": src.is_enabled}


@router.post("/{source_id}/config")
def update_source_config(source_id: int, payload: UpdateSourceConfigRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    src = db.get(Source, source_id)
    if not src:
        raise HTTPException(status_code=404, detail="Source not found.")
    if payload.search_terms is not None:
        terms = [t.strip() for t in payload.search_terms.split(",") if t.strip()] if isinstance(payload.search_terms, str) else payload.search_terms
        src.search_terms_json = json.dumps(terms)
    if payload.rate_limit_rpm is not None:
        src.rate_limit_rpm = max(1, payload.rate_limit_rpm)
    if payload.default_buyer_premium_pct is not None:
        src.default_buyer_premium_pct = max(0.0, payload.default_buyer_premium_pct)
    if payload.default_tax_pct is not None:
        src.default_tax_pct = max(0.0, payload.default_tax_pct)
    if payload.permission_status is not None:
        src.permission_status = payload.permission_status
    if payload.compliance_notes is not None:
        src.compliance_notes = payload.compliance_notes
    db.commit()
    log_audit(db, "source_config_updated", "source", src.id, {"code": src.code}, user=admin, request=request)
    return {"ok": True}


@router.post("/poll")
def poll_sources(payload: PollRequest, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    # Dispatch to Celery + Redis if worker requested, or execute directly when inline
    if payload.use_async_celery:
        try:
            from app.workers.tasks import poll_sources_task
            task = poll_sources_task.delay(payload.source_id, user.id)
            log_audit(db, "sources_poll_queued", "source", payload.source_id, {"celery_task_id": task.id}, user=user, request=request)
            return {"ok": True, "queued": True, "celery_task_id": task.id, "results": []}
        except Exception:
            pass

    results = run_poll_cycle(db, only_source_id=payload.source_id, user_id=user.id, run_type="manual")
    log_audit(db, "sources_polled", "source", payload.source_id, {"results": results}, user=user, request=request)
    return {"ok": True, "queued": False, "results": results}


@router.post("/playwright-run")
def trigger_playwright_scrape(payload: PlaywrightScrapeRequest, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    src = db.get(Source, payload.source_id) if payload.source_id else db.query(Source).filter(Source.code == "playwright_authorised").first()
    if not src:
        raise HTTPException(status_code=404, detail="Playwright source not found.")
    if src.permission_status in ("restricted_by_terms", "pending_approval"):
        raise HTTPException(status_code=400, detail=f"Compliance Block: {src.compliance_notes}")

    t0 = time.perf_counter()
    run_row = ScraperRun(source_id=src.id, run_type="playwright", triggered_by=user.id, status="running")
    db.add(run_row)
    db.commit()
    db.refresh(run_row)

    res = run_playwright_collection(
        src.name,
        target_url=payload.target_url,
        use_demo_catalog=payload.run_demo_catalog or not bool(payload.target_url),
        buyer_premium_pct=src.default_buyer_premium_pct,
        tax_pct=src.default_tax_pct,
    )
    if res["status"] == "blocked":
        msg = "; ".join(res["warnings"])
        run_row.status = "blocked"
        run_row.error_message = msg
        run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
        run_row.finished_at = datetime.now(timezone.utc)
        db.commit()
        raise HTTPException(status_code=400, detail=msg)

    stats = ingest_batch(db, src, res["listings"])
    run_row.status = "success"
    run_row.listings_fetched = stats["fetched"]
    run_row.listings_created = stats["created"]
    run_row.listings_updated = stats["updated"]
    run_row.alerts_triggered = stats["alerts"]
    run_row.error_message = "; ".join(res["warnings"]) if res["warnings"] else None
    run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
    run_row.finished_at = datetime.now(timezone.utc)
    src.last_run_at = run_row.finished_at
    src.last_status = "success"
    src.last_error = run_row.error_message
    db.commit()

    log_audit(db, "playwright_scrape_completed", "source", src.id, stats, user=user, request=request)
    return {"ok": True, "stats": stats, "warnings": res["warnings"]}


@router.post("/import-feed")
def import_feed(payload: ImportFeedRequest, request: Request, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    src = db.get(Source, payload.source_id)
    if not src:
        raise HTTPException(status_code=404, detail="Target source not found.")
    if not payload.content.strip():
        raise HTTPException(status_code=422, detail="Feed content cannot be empty.")

    t0 = time.perf_counter()
    run_row = ScraperRun(source_id=src.id, run_type="feed_import", triggered_by=user.id, status="running")
    db.add(run_row)
    db.commit()
    db.refresh(run_row)

    try:
        fmt = payload.format.lower()
        raw = parse_csv_feed(payload.content, src.name, src.default_buyer_premium_pct, src.default_tax_pct) if fmt == "csv" else parse_json_feed(payload.content, src.name, src.default_buyer_premium_pct, src.default_tax_pct)
        stats = ingest_batch(db, src, raw)
        run_row.status = "success"
        run_row.listings_fetched = stats["fetched"]
        run_row.listings_created = stats["created"]
        run_row.listings_updated = stats["updated"]
        run_row.alerts_triggered = stats["alerts"]
        run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
        run_row.finished_at = datetime.now(timezone.utc)
        src.last_run_at = run_row.finished_at
        src.last_status = "success"
        src.last_error = None
        db.commit()
        log_audit(db, "partner_feed_imported", "source", src.id, stats, user=user, request=request)
        return {"ok": True, "stats": stats}
    except Exception as exc:
        run_row.status = "error"
        run_row.error_message = str(exc)
        run_row.duration_ms = int((time.perf_counter() - t0) * 1000)
        run_row.finished_at = datetime.now(timezone.utc)
        db.commit()
        raise HTTPException(status_code=422, detail=str(exc))
