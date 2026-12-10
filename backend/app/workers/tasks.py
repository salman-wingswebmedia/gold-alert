from __future__ import annotations

from app.database import SessionLocal
from app.models import Source, User
from app.security import log_audit
from app.services.calculator import recalculate_active_deals
from app.services.connectors.pipeline import ingest_batch, run_poll_cycle
from app.services.connectors.playwright_scraper import run_playwright_collection
from app.services.pricing import fetch_and_store_rates
from app.workers.celery_app import celery_app


@celery_app.task(name="app.workers.tasks.refresh_rates_task")
def refresh_rates_task(recalculate: bool = True) -> dict:
    db = SessionLocal()
    try:
        rate = fetch_and_store_rates(db)
        recalc = recalculate_active_deals(db, rate) if recalculate else 0
        log_audit(db, "celery_rates_refreshed", "metal_rate_history", rate.id, {"provider": rate.provider, "recalculated": recalc})
        return {"ok": True, "rate_id": rate.id, "provider": rate.provider, "xau_gbp_oz": rate.xau_gbp_oz, "recalculated": recalc}
    finally:
        db.close()


@celery_app.task(name="app.workers.tasks.poll_sources_task")
def poll_sources_task(source_id: int | None = None, user_id: int | None = None) -> dict:
    db = SessionLocal()
    try:
        results = run_poll_cycle(db, only_source_id=source_id, user_id=user_id, run_type="celery")
        user = db.get(User, user_id) if user_id else None
        log_audit(db, "celery_sources_polled", "source", source_id, {"results": results}, user=user)
        return {"ok": True, "results": results}
    finally:
        db.close()


@celery_app.task(name="app.workers.tasks.run_playwright_task")
def run_playwright_task(source_id: int, target_url: str | None = None, use_demo_catalog: bool = True, user_id: int | None = None) -> dict:
    db = SessionLocal()
    try:
        src = db.get(Source, source_id)
        if not src:
            return {"ok": False, "error": "Source not found"}
        if src.permission_status in ("restricted_by_terms", "pending_approval"):
            return {"ok": False, "status": "blocked", "error": f"Compliance block: {src.compliance_notes}"}

        res = run_playwright_collection(
            src.name,
            target_url=target_url,
            use_demo_catalog=use_demo_catalog,
            buyer_premium_pct=src.default_buyer_premium_pct,
            tax_pct=src.default_tax_pct,
        )
        if res["status"] == "blocked":
            return {"ok": False, "status": "blocked", "warnings": res["warnings"]}
        stats = ingest_batch(db, src, res["listings"])
        return {"ok": True, "status": "success", "stats": stats, "warnings": res["warnings"]}
    finally:
        db.close()
