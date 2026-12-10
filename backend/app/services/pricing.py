from __future__ import annotations

import json
import random
from datetime import datetime, timedelta, timezone
import httpx
from sqlalchemy import desc
from sqlalchemy.orm import Session

from app.models import MetalRateHistory
from app.security import get_setting

TROY_OZ_GRAMS = 31.1034768

CARAT_FRACTIONS: dict[str, float] = {
    "9ct": 0.37500,
    "14ct": 0.58500,
    "18ct": 0.75000,
    "21ct": 0.87500,
    "22ct": 0.91667,
    "24ct": 1.00000,
}

CARAT_LABELS: dict[str, str] = {
    "9ct": "9ct (375)",
    "14ct": "14ct (585)",
    "18ct": "18ct (750)",
    "21ct": "21ct (875)",
    "22ct": "22ct (916)",
    "24ct": "24ct (999)",
}


def format_age(seconds: int) -> str:
    if seconds < 60:
        return f"{seconds}s ago"
    if seconds < 3600:
        return f"{seconds // 60}m ago"
    if seconds < 86400:
        return f"{seconds // 3600}h ago"
    return f"{seconds // 86400}d ago"


def serialize_rate(row: MetalRateHistory) -> dict:
    fetched = row.fetched_at
    if fetched.tzinfo is None:
        fetched = fetched.replace(tzinfo=timezone.utc)
    age_sec = max(0, int((datetime.now(timezone.utc) - fetched).total_seconds()))

    return {
        "id": row.id,
        "provider": row.provider,
        "base_currency": row.base_currency,
        "xau_gbp_oz": round(row.xau_gbp_oz, 4),
        "xag_gbp_oz": round(row.xag_gbp_oz, 4),
        "xpt_gbp_oz": round(row.xpt_gbp_oz, 4),
        "xpd_gbp_oz": round(row.xpd_gbp_oz, 4),
        "xau_gbp_g": round(row.xau_gbp_g, 4),
        "xag_gbp_g": round(row.xag_gbp_g, 4),
        "xpt_gbp_g": round(row.xpt_gbp_g, 4),
        "xpd_gbp_g": round(row.xpd_gbp_g, 4),
        "gbp_usd": round(row.gbp_usd, 6),
        "gbp_eur": round(row.gbp_eur, 6),
        "carat_9_gbp_g": round(row.carat_9_gbp_g, 4),
        "carat_14_gbp_g": round(row.carat_14_gbp_g, 4),
        "carat_18_gbp_g": round(row.carat_18_gbp_g, 4),
        "carat_21_gbp_g": round(row.carat_21_gbp_g, 4),
        "carat_22_gbp_g": round(row.carat_22_gbp_g, 4),
        "carat_24_gbp_g": round(row.carat_24_gbp_g, 4),
        "is_simulated": row.is_simulated,
        "status": row.status,
        "error_message": row.error_message,
        "fetched_at": fetched.isoformat(),
        "rate_age_seconds": age_sec,
        "rate_age_label": format_age(age_sec),
        "carats": {
            "9ct": {"label": CARAT_LABELS["9ct"], "purity": 0.375, "per_g": round(row.carat_9_gbp_g, 4), "per_oz": round(row.carat_9_gbp_g * TROY_OZ_GRAMS, 2)},
            "14ct": {"label": CARAT_LABELS["14ct"], "purity": 0.585, "per_g": round(row.carat_14_gbp_g, 4), "per_oz": round(row.carat_14_gbp_g * TROY_OZ_GRAMS, 2)},
            "18ct": {"label": CARAT_LABELS["18ct"], "purity": 0.750, "per_g": round(row.carat_18_gbp_g, 4), "per_oz": round(row.carat_18_gbp_g * TROY_OZ_GRAMS, 2)},
            "21ct": {"label": CARAT_LABELS["21ct"], "purity": 0.875, "per_g": round(row.carat_21_gbp_g, 4), "per_oz": round(row.carat_21_gbp_g * TROY_OZ_GRAMS, 2)},
            "22ct": {"label": CARAT_LABELS["22ct"], "purity": 0.91667, "per_g": round(row.carat_22_gbp_g, 4), "per_oz": round(row.carat_22_gbp_g * TROY_OZ_GRAMS, 2)},
            "24ct": {"label": CARAT_LABELS["24ct"], "purity": 1.000, "per_g": round(row.carat_24_gbp_g, 4), "per_oz": round(row.carat_24_gbp_g * TROY_OZ_GRAMS, 2)},
        },
    }


def latest_rate(db: Session) -> MetalRateHistory | None:
    return db.query(MetalRateHistory).order_by(desc(MetalRateHistory.fetched_at), desc(MetalRateHistory.id)).first()


def rate_history(db: Session, hours: int = 168, limit: int = 180) -> list[dict]:
    cutoff = datetime.now(timezone.utc) - timedelta(hours=hours)
    rows = (
        db.query(MetalRateHistory)
        .filter(MetalRateHistory.fetched_at >= cutoff)
        .order_by(MetalRateHistory.fetched_at.asc(), MetalRateHistory.id.asc())
        .limit(limit)
        .all()
    )
    return [serialize_rate(r) for r in rows]


def recent_snapshots(db: Session, limit: int = 30) -> list[dict]:
    rows = db.query(MetalRateHistory).order_by(desc(MetalRateHistory.fetched_at), desc(MetalRateHistory.id)).limit(limit).all()
    return [serialize_rate(r) for r in rows]


def store_snapshot(
    db: Session,
    provider: str,
    oz_rates: dict[str, float],
    is_simulated: bool = False,
    status: str = "ok",
    error_message: str | None = None,
    raw_payload: str | None = None,
    fetched_at: datetime | None = None,
) -> MetalRateHistory:
    xau_oz = round(float(oz_rates["xau_gbp_oz"]), 4)
    xag_oz = round(float(oz_rates["xag_gbp_oz"]), 4)
    xpt_oz = round(float(oz_rates["xpt_gbp_oz"]), 4)
    xpd_oz = round(float(oz_rates["xpd_gbp_oz"]), 4)

    xau_g = round(xau_oz / TROY_OZ_GRAMS, 4)
    xag_g = round(xag_oz / TROY_OZ_GRAMS, 4)
    xpt_g = round(xpt_oz / TROY_OZ_GRAMS, 4)
    xpd_g = round(xpd_oz / TROY_OZ_GRAMS, 4)

    row = MetalRateHistory(
        provider=provider,
        base_currency="GBP",
        xau_gbp_oz=xau_oz,
        xag_gbp_oz=xag_oz,
        xpt_gbp_oz=xpt_oz,
        xpd_gbp_oz=xpd_oz,
        xau_gbp_g=xau_g,
        xag_gbp_g=xag_g,
        xpt_gbp_g=xpt_g,
        xpd_gbp_g=xpd_g,
        gbp_usd=round(float(oz_rates["gbp_usd"]), 6),
        gbp_eur=round(float(oz_rates["gbp_eur"]), 6),
        carat_9_gbp_g=round(xau_g * CARAT_FRACTIONS["9ct"], 4),
        carat_14_gbp_g=round(xau_g * CARAT_FRACTIONS["14ct"], 4),
        carat_18_gbp_g=round(xau_g * CARAT_FRACTIONS["18ct"], 4),
        carat_21_gbp_g=round(xau_g * CARAT_FRACTIONS["21ct"], 4),
        carat_22_gbp_g=round(xau_g * CARAT_FRACTIONS["22ct"], 4),
        carat_24_gbp_g=round(xau_g * CARAT_FRACTIONS["24ct"], 4),
        is_simulated=is_simulated,
        status=status,
        error_message=error_message,
        raw_payload=raw_payload,
        fetched_at=fetched_at or datetime.now(timezone.utc),
    )
    db.add(row)
    db.commit()
    db.refresh(row)
    return row


def _fetch_frankfurter_fx() -> tuple[float, float] | None:
    try:
        with httpx.Client(timeout=6.0) as client:
            r = client.get("https://api.frankfurter.dev/v1/latest", params={"base": "GBP", "symbols": "USD,EUR"})
            if r.status_code == 200:
                rates = r.json().get("rates") or {}
                if rates.get("USD") and rates.get("EUR"):
                    return float(rates["USD"]), float(rates["EUR"])
    except Exception:
        pass
    return None


def _get_with_timeout_retry(client: httpx.Client, url: str, params: dict) -> dict:
    last_exc: Exception | None = None
    for _ in range(2):
        try:
            resp = client.get(url, params=params)
            resp.raise_for_status()
            return resp.json()
        except httpx.TimeoutException as exc:
            last_exc = exc
    raise last_exc or RuntimeError("MetalpriceAPI request timed out")


def _fetch_metalpriceapi(api_key: str) -> tuple[dict[str, float], str, str | None]:
    timeout = httpx.Timeout(20.0, connect=8.0)
    with httpx.Client(timeout=timeout) as client:
        data = _get_with_timeout_retry(
            client,
            "https://api.metalpriceapi.com/v1/latest",
            {"api_key": api_key, "base": "GBP", "currencies": "XAU,XAG,XPT,XPD,USD,EUR"},
        )

        used_usd_fallback = False
        if not data.get("success") or not data.get("rates"):
            err = data.get("error") or {}
            code = err.get("statusCode") or err.get("code")
            # Free MetalpriceAPI plans restrict base=GBP (statusCode 105); automatically retry with base=USD
            if str(code) in ("105", "106", "201") or "base" in str(err.get("message", "")).lower():
                data = _get_with_timeout_retry(
                    client,
                    "https://api.metalpriceapi.com/v1/latest",
                    {"api_key": api_key, "base": "USD", "currencies": "XAU,XAG,XPT,XPD,GBP,EUR"},
                )
                used_usd_fallback = True

        if not data.get("success") or not data.get("rates"):
            err = data.get("error") or {}
            msg = err.get("message") or err.get("info") or "Invalid MetalpriceAPI response"
            raise RuntimeError(str(msg))

    rates = data["rates"]
    warnings: list[str] = []

    if used_usd_fallback:
        gbp_per_usd = float(rates.get("GBP") or 0.0)
        if gbp_per_usd <= 0.0:
            raise RuntimeError("Missing GBP FX quote in MetalpriceAPI USD-base response")
        gbp_usd = 1.0 / gbp_per_usd
        eur_per_usd = float(rates.get("EUR") or 0.0)
        gbp_eur = (eur_per_usd / gbp_per_usd) if eur_per_usd > 0 else 1.195

        def oz_gbp_from_usd(sym: str, fallback_gbp: float) -> float:
            if rates.get(f"USD{sym}") and float(rates[f"USD{sym}"]) > 1.0:
                return float(rates[f"USD{sym}"]) * gbp_per_usd
            if rates.get(sym) and float(rates[sym]) > 0.0:
                return (1.0 / float(rates[sym])) * gbp_per_usd
            warnings.append(f"{sym} unavailable on current MetalpriceAPI plan")
            return fallback_gbp

        return {
            "xau_gbp_oz": oz_gbp_from_usd("XAU", 2908.0),
            "xag_gbp_oz": oz_gbp_from_usd("XAG", 36.0),
            "xpt_gbp_oz": oz_gbp_from_usd("XPT", 1052.0),
            "xpd_gbp_oz": oz_gbp_from_usd("XPD", 744.0),
            "gbp_usd": gbp_usd,
            "gbp_eur": gbp_eur,
        }, json.dumps(data), ("; ".join(warnings) if warnings else None)

    def oz_gbp(sym: str, fallback_gbp: float) -> float:
        if rates.get(f"GBP{sym}") and float(rates[f"GBP{sym}"]) > 1.0:
            return float(rates[f"GBP{sym}"])
        if rates.get(sym) and float(rates[sym]) > 0.0:
            return 1.0 / float(rates[sym])
        warnings.append(f"{sym} unavailable on current MetalpriceAPI plan")
        return fallback_gbp

    fx_fallback = _fetch_frankfurter_fx() or (1.300, 1.195)
    return {
        "xau_gbp_oz": oz_gbp("XAU", 2908.0),
        "xag_gbp_oz": oz_gbp("XAG", 36.0),
        "xpt_gbp_oz": oz_gbp("XPT", 1052.0),
        "xpd_gbp_oz": oz_gbp("XPD", 744.0),
        "gbp_usd": float(rates.get("USD") or fx_fallback[0]),
        "gbp_eur": float(rates.get("EUR") or fx_fallback[1]),
    }, json.dumps(data), ("; ".join(warnings) if warnings else None)


def _fetch_goldapi(api_key: str, fx_key: str = "") -> tuple[dict[str, float], str]:
    headers = {"x-access-token": api_key, "Content-Type": "application/json"}
    metals: dict[str, float] = {}
    raw_bag: dict = {}
    with httpx.Client(timeout=12.0) as client:
        for sym in ("XAU", "XAG", "XPT", "XPD"):
            r = client.get(f"https://www.goldapi.io/api/{sym}/GBP", headers=headers)
            r.raise_for_status()
            d = r.json()
            if not d.get("price"):
                raise RuntimeError(f"GoldAPI missing {sym}/GBP price")
            metals[sym] = float(d["price"])
            raw_bag[sym] = d

        fx_live = _fetch_frankfurter_fx()
        gbp_usd, gbp_eur = fx_live if fx_live else (1.3000, 1.1950)
        if fx_key:
            try:
                fx_r = client.get(f"https://v6.exchangerate-api.com/v6/{fx_key}/latest/GBP")
                fx_d = fx_r.json()
                conv = fx_d.get("conversion_rates") or {}
                gbp_usd = float(conv.get("USD", gbp_usd))
                gbp_eur = float(conv.get("EUR", gbp_eur))
            except Exception:
                pass

    return {
        "xau_gbp_oz": metals["XAU"],
        "xag_gbp_oz": metals["XAG"],
        "xpt_gbp_oz": metals["XPT"],
        "xpd_gbp_oz": metals["XPD"],
        "gbp_usd": gbp_usd,
        "gbp_eur": gbp_eur,
    }, json.dumps(raw_bag)


def _generate_simulated_rates(db: Session) -> dict[str, float]:
    prev = latest_rate(db)
    fx_live = _fetch_frankfurter_fx()
    use_prev = prev is not None and prev.xau_gbp_oz >= 2600.0
    base = {
        "xau_gbp_oz": prev.xau_gbp_oz if use_prev else 2908.50,
        "xag_gbp_oz": prev.xag_gbp_oz if use_prev else 36.05,
        "xpt_gbp_oz": prev.xpt_gbp_oz if use_prev else 1052.40,
        "xpd_gbp_oz": prev.xpd_gbp_oz if use_prev else 744.20,
        "gbp_usd": fx_live[0] if fx_live else (prev.gbp_usd if use_prev else 1.3010),
        "gbp_eur": fx_live[1] if fx_live else (prev.gbp_eur if use_prev else 1.1950),
    }

    def drift(val: float, pct: float, lo: float, hi: float) -> float:
        factor = 1.0 + random.uniform(-pct, pct)
        return max(lo, min(hi, val * factor))

    return {
        "xau_gbp_oz": drift(base["xau_gbp_oz"], 0.0025, 2600.0, 3400.0),
        "xag_gbp_oz": drift(base["xag_gbp_oz"], 0.0040, 28.0, 48.0),
        "xpt_gbp_oz": drift(base["xpt_gbp_oz"], 0.0035, 850.0, 1300.0),
        "xpd_gbp_oz": drift(base["xpd_gbp_oz"], 0.0040, 600.0, 1000.0),
        "gbp_usd": base["gbp_usd"] if fx_live else drift(base["gbp_usd"], 0.0012, 1.20, 1.40),
        "gbp_eur": base["gbp_eur"] if fx_live else drift(base["gbp_eur"], 0.0012, 1.10, 1.28),
    }


def fetch_and_store_rates(db: Session, force_mode: str | None = None) -> MetalRateHistory:
    provider = force_mode or str(get_setting(db, "metals_provider", "simulator"))
    mp_key = str(get_setting(db, "metalpriceapi_key", "") or "").strip()
    ga_key = str(get_setting(db, "goldapi_key", "") or "").strip()
    fx_key = str(get_setting(db, "exchangerate_api_key", "") or "").strip()

    payload = None
    raw_json = None
    error_message = None
    used_provider = provider
    is_sim = False
    status = "ok"

    if provider == "metalpriceapi" and mp_key:
        try:
            payload, raw_json, warn = _fetch_metalpriceapi(mp_key)
            used_provider = "MetalpriceAPI"
            if warn:
                error_message = warn
        except Exception as exc:
            error_message = f"MetalpriceAPI error: {exc}"
    elif provider == "goldapi" and ga_key:
        try:
            payload, raw_json = _fetch_goldapi(ga_key, fx_key)
            used_provider = "GoldAPI.io"
        except Exception as exc:
            error_message = f"GoldAPI.io error: {exc}"
    elif provider != "simulator":
        error_message = f"Provider '{provider}' selected without API credentials; using fallback Simulator Feed."

    if payload is None:
        is_sim = True
        status = "fallback" if error_message else "ok"
        used_provider = f"{used_provider} (Fallback Sim)" if error_message else "Simulator Feed"
        payload = _generate_simulated_rates(db)

    return store_snapshot(db, used_provider, payload, is_sim, status, error_message, raw_json)


def refresh_if_stale(db: Session) -> MetalRateHistory:
    cur = latest_rate(db)
    interval = max(30, int(get_setting(db, "pricing_refresh_seconds", 300)))
    if cur:
        fetched = cur.fetched_at if cur.fetched_at.tzinfo else cur.fetched_at.replace(tzinfo=timezone.utc)
        age = (datetime.now(timezone.utc) - fetched).total_seconds()
        if age < interval:
            return cur
    return fetch_and_store_rates(db)


def convert_to_gbp(amount: float, currency: str, rate: MetalRateHistory | None) -> float:
    curr = (currency or "GBP").strip().upper()
    if curr in ("", "GBP") or not rate:
        return round(amount, 2)
    if curr == "USD" and rate.gbp_usd > 0:
        return round(amount / rate.gbp_usd, 2)
    if curr == "EUR" and rate.gbp_eur > 0:
        return round(amount / rate.gbp_eur, 2)
    return round(amount, 2)
