from __future__ import annotations

from contextlib import asynccontextmanager
import redis as redis_lib
from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware
from sqlalchemy import text

from app.config import get_settings
from app.database import SessionLocal, engine
from app.routers import alerts, auth, dashboard, deals, pricing, refiners, sources, users
from app.services.seeder import ensure_seeded

settings = get_settings()


@asynccontextmanager
async def lifespan(app: FastAPI):
    db = SessionLocal()
    try:
        ensure_seeded(db)
    finally:
        db.close()
    yield


app = FastAPI(
    title=settings.app_name,
    version="2.0.0",
    lifespan=lifespan,
)

app.add_middleware(
    CORSMiddleware,
    allow_origins=settings.cors_origin_list,
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)

app.include_router(auth.router)
app.include_router(dashboard.router)
app.include_router(pricing.router)
app.include_router(deals.router)
app.include_router(refiners.router)
app.include_router(sources.router)
app.include_router(alerts.router)
app.include_router(users.router)


@app.get("/api/health")
def health():
    pg_ok = False
    redis_ok = False
    try:
        with engine.connect() as conn:
            conn.execute(text("SELECT 1"))
            pg_ok = True
    except Exception:
        pg_ok = False

    try:
        r = redis_lib.from_url(settings.redis_url, socket_connect_timeout=1.5)
        redis_ok = bool(r.ping())
    except Exception:
        redis_ok = False

    return {
        "ok": pg_ok,
        "postgresql": pg_ok,
        "redis": redis_ok,
        "service": "YourGold2Cash FastAPI",
    }
