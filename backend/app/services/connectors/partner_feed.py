from __future__ import annotations

import csv
import io
import json
import time


def parse_json_feed(content: str, source_name: str, default_premium_pct: float = 0.0, default_tax_pct: float = 0.0) -> list[dict]:
    decoded = json.loads(content)
    items = decoded.get("items") or decoded.get("lots") or decoded.get("listings") if isinstance(decoded, dict) else decoded
    if not isinstance(items, list):
        raise ValueError("JSON feed must contain an array of lots/listings.")
    return [_normalize_row(row, source_name, default_premium_pct, default_tax_pct, i) for i, row in enumerate(items) if isinstance(row, dict)]


def parse_csv_feed(content: str, source_name: str, default_premium_pct: float = 0.0, default_tax_pct: float = 0.0) -> list[dict]:
    reader = csv.DictReader(io.StringIO(content.strip()))
    if not reader.fieldnames:
        raise ValueError("CSV feed must include a header row.")
    out: list[dict] = []
    for i, row in enumerate(reader):
        norm = {str(k).strip().lower(): (v or "").strip() for k, v in row.items() if k}
        out.append(_normalize_row(norm, source_name, default_premium_pct, default_tax_pct, i))
    if not out:
        raise ValueError("CSV feed contained zero rows.")
    return out


def _normalize_row(row: dict, source_name: str, default_premium_pct: float, default_tax_pct: float, idx: int) -> dict:
    ask = float(row.get("ask_price") or row.get("price") or row.get("current_bid") or row.get("estimate_low") or 0.0)
    prem_pct = float(row["buyer_premium_pct"]) if str(row.get("buyer_premium_pct", "")).strip() else default_premium_pct
    buyer_prem = float(row["buyer_premium"]) if str(row.get("buyer_premium", "")).strip() else round(ask * (prem_pct / 100.0), 2)
    taxes = float(row["taxes"]) if str(row.get("taxes", "")).strip() else round(buyer_prem * (default_tax_pct / 100.0), 2)

    return {
        "external_listing_id": str(row.get("listing_id") or row.get("external_id") or row.get("lot_number") or f"FEED-{int(time.time())}-{idx}"),
        "lot_number": row.get("lot_number") or None,
        "seller_or_house": str(row.get("auction_house") or row.get("seller") or source_name),
        "title": str(row.get("title") or "Untitled Lot"),
        "description": str(row.get("description") or ""),
        "listing_url": str(row.get("listing_url") or row.get("url") or ""),
        "image_url": str(row.get("image_url") or "/icons/gold-ring.svg"),
        "category": str(row.get("category") or "Auction Catalogue"),
        "availability_status": str(row.get("status") or "active"),
        "native_currency": str(row.get("currency") or "GBP").upper(),
        "ask_price_native": ask,
        "shipping_native": float(row.get("shipping") or 0.0),
        "buyer_premium_native": buyer_prem,
        "taxes_native": taxes,
        "explicit_carat": row.get("carat") or row.get("purity") or None,
        "explicit_weight_g": float(row["weight_g"]) if str(row.get("weight_g", "")).strip() else None,
        "explicit_net_weight_g": float(row["net_weight_g"]) if str(row.get("net_weight_g", "")).strip() else None,
    }
