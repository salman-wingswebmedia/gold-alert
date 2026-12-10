from __future__ import annotations

import base64
import re
from datetime import datetime, timezone
import httpx
from sqlalchemy.orm import Session
from app.security import get_setting


def fetch_ebay_listings(db: Session, source_code: str, marketplace_id: str, search_terms: list[str]) -> dict:
    client_id = str(get_setting(db, "ebay_client_id", "") or "").strip()
    client_secret = str(get_setting(db, "ebay_client_secret", "") or "").strip()
    env = str(get_setting(db, "ebay_environment", "sandbox") or "sandbox")

    if not client_id or not client_secret:
        return {
            "listings": _generate_simulator_listings(marketplace_id),
            "mode": "simulator",
            "rate_limit_remaining": 5000,
            "warnings": [f"eBay Browse API credentials not configured; running Simulator Feed for {marketplace_id}"],
        }

    base_url = "https://api.ebay.com" if env == "production" else "https://api.sandbox.ebay.com"
    basic_auth = base64.b64encode(f"{client_id}:{client_secret}".encode("utf-8")).decode("utf-8")

    with httpx.Client(timeout=httpx.Timeout(12.0, connect=6.0)) as client:
        try:
            tok_resp = client.post(
                f"{base_url}/identity/v1/oauth2/token",
                headers={"Content-Type": "application/x-www-form-urlencoded", "Authorization": f"Basic {basic_auth}"},
                data={"grant_type": "client_credentials", "scope": "https://api.ebay.com/oauth/api_scope"},
            )
        except httpx.TimeoutException as exc:
            raise RuntimeError(f"Connection to {base_url} timed out (verify network/VPN access to eBay API).") from exc
        if tok_resp.status_code >= 400:
            err_msg = f"HTTP {tok_resp.status_code}"
            try:
                err_json = tok_resp.json()
                err_code = err_json.get("error") or ""
                err_desc = err_json.get("error_description") or ""
                if err_code or err_desc:
                    err_msg = f"{tok_resp.status_code} {err_code}: {err_desc}".strip(": ")
            except Exception:
                pass
            raise RuntimeError(
                f"eBay OAuth failed ({err_msg}). Verify your {env} App ID & Cert ID in Alerts & API Vault "
                "and ensure the Production keyset is active on developer.ebay.com."
            )
        token = tok_resp.json().get("access_token")
        if not token:
            raise RuntimeError("Missing eBay access_token in OAuth response")

        headers = {"Authorization": f"Bearer {token}", "X-EBAY-C-MARKETPLACE-ID": marketplace_id, "Accept": "application/json"}
        terms = search_terms[:4] if search_terms else ["9ct scrap gold", "18ct gold chain", "gold sovereign coin"]
        collected: list[dict] = []
        seen: set[str] = set()
        warnings: list[str] = []

        for q in terms:
            try:
                sr = client.get(
                    f"{base_url}/buy/browse/v1/item_summary/search",
                    headers=headers,
                    params={"q": q, "limit": 20, "filter": "buyingOptions:{FIXED_PRICE|AUCTION}"},
                )
                sr.raise_for_status()
                items = sr.json().get("itemSummaries") or []
            except Exception as exc:
                warnings.append(f"Query '{q}' failed: {exc}")
                continue

            for item in items:
                item_id = str(item.get("itemId") or "")
                if not item_id or item_id in seen:
                    continue
                seen.add(item_id)
                detail = None
                try:
                    dr = client.get(f"{base_url}/buy/browse/v1/item/{item_id}", headers=headers)
                    if dr.status_code == 200:
                        detail = dr.json()
                except Exception:
                    detail = None
                collected.append(_normalize_ebay_item(item, detail, marketplace_id))

    if env == "sandbox" and not collected:
        warnings.append(
            "eBay Sandbox returned 0 items (api.sandbox.ebay.com only holds synthetic test items, not live marketplace listings). Enter Production App Keys and switch eBay Environment to Production for real listings."
        )

    return {
        "listings": collected,
        "mode": f"live_api_{env}",
        "rate_limit_remaining": None,
        "warnings": warnings,
    }


def _normalize_ebay_item(summary: dict, detail: dict | None, marketplace_id: str) -> dict:
    src = detail or summary
    price_obj = src.get("price") or summary.get("currentBidPrice") or {}
    price = float(price_obj.get("value") or 0.0)
    curr = str(price_obj.get("currency") or ("USD" if marketplace_id == "EBAY_US" else "GBP"))

    ship = 0.0
    ship_opts = src.get("shippingOptions") or []
    if ship_opts and ship_opts[0].get("shippingCost", {}).get("value") is not None:
        ship = float(ship_opts[0]["shippingCost"]["value"])

    explicit_carat = None
    explicit_weight = None
    aspects_lines = []
    for asp in src.get("localizedAspects") or []:
        n = str(asp.get("name") or "")
        v = str(asp.get("value") or "")
        aspects_lines.append(f"{n}: {v}")
        nl = n.lower()
        if any(k in nl for k in ("purity", "karat", "carat", "fineness")):
            explicit_carat = v
        if any(k in nl for k in ("weight", "gram")):
            m = re.search(r"(\d+(?:\.\d+)?)", v)
            if m:
                explicit_weight = float(m.group(1))

    desc = re.sub(r"<[^>]+>", " ", str((detail or {}).get("shortDescription") or (detail or {}).get("description") or "")).strip()
    if aspects_lines:
        desc = (desc + "\nItem Specifics: " + " | ".join(aspects_lines)).strip()

    end_time = None
    if src.get("itemEndDate"):
        try:
            end_time = datetime.fromisoformat(str(src["itemEndDate"]).replace("Z", "+00:00"))
        except Exception:
            end_time = None

    return {
        "external_listing_id": str(summary["itemId"]),
        "seller_or_house": str((src.get("seller") or {}).get("username") or "eBay Seller"),
        "title": str(src.get("title") or ""),
        "description": desc,
        "listing_url": str(src.get("itemWebUrl") or ""),
        "image_url": str((src.get("image") or {}).get("imageUrl") or ""),
        "extra_images": [img["imageUrl"] for img in (src.get("additionalImages") or []) if img.get("imageUrl")],
        "category": str(src.get("categoryPath") or "Fine Jewellery"),
        "availability_status": "active",
        "auction_end_time": end_time,
        "native_currency": curr,
        "ask_price_native": price,
        "shipping_native": ship,
        "buyer_premium_native": 0.0,
        "taxes_native": 0.0,
        "explicit_carat": explicit_carat,
        "explicit_weight_g": explicit_weight,
    }


def _generate_simulator_listings(marketplace_id: str) -> list[dict]:
    if marketplace_id == "EBAY_US":
        return [
            {
                "external_listing_id": "SIM-US-14K-ROPE-01",
                "seller_or_house": "heritage_pawn_ny",
                "title": 'Solid 14k Yellow Gold Rope Chain Necklace 22" 18.4g Marked 585',
                "description": "Estate find solid 14k yellow gold diamond-cut rope chain. Stamped 585 on clasp, acid & XRF tested solid 14k. Weight 18.4 grams on jeweller scale. No stones.",
                "listing_url": "https://www.ebay.com/itm/000000000001",
                "image_url": "/icons/gold-chain.svg",
                "category": "Chains & Necklaces",
                "availability_status": "active",
                "native_currency": "USD",
                "ask_price_native": 695.00,
                "shipping_native": 18.00,
                "explicit_carat": "14ct",
                "explicit_weight_g": 18.40,
            },
            {
                "external_listing_id": "SIM-US-KRUGER-02",
                "seller_or_house": "midwest_estate_coins",
                "title": "1979 South Africa 1 oz Gold Krugerrand Coin 22k Bullion",
                "description": "Genuine 1979 South African Krugerrand 1 troy ounce fine gold content (33.93g gross weight, 22ct / 916 gold).",
                "listing_url": "https://www.ebay.com/itm/000000000002",
                "image_url": "/icons/gold-coin.svg",
                "category": "Bullion Coins",
                "availability_status": "active",
                "native_currency": "USD",
                "ask_price_native": 2390.00,
                "shipping_native": 25.00,
                "explicit_carat": "22ct",
                "explicit_weight_g": 33.93,
            },
        ]

    return [
        {
            "external_listing_id": "SIM-UK-18CT-CURB-01",
            "seller_or_house": "birmingham_estate_clear",
            "title": "18ct Yellow Gold Curb Bracelet Hallmarked 750 - 24.6g Solid",
            "description": "Heavy solid 18ct gold curb link bracelet with full Birmingham 750 hallmark and safety chain. Verified gross & net gold weight 24.6 grams.",
            "listing_url": "https://www.ebay.co.uk/itm/000000000101",
            "image_url": "/icons/gold-bangle.svg",
            "category": "Bracelets & Bangles",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 940.00,
            "shipping_native": 8.50,
            "explicit_carat": "18ct",
            "explicit_weight_g": 24.60,
        },
        {
            "external_listing_id": "SIM-UK-9CT-SCRAP-02",
            "seller_or_house": "yorkshire_jewels_uk",
            "title": "9ct Gold Scrap Jewellery Job Lot Broken Chains Rings 375 Hallmark 31.2 grams",
            "description": "Job lot of broken and wearable 9ct solid gold chains, signet rings and a damaged locket. Every piece hallmarked 375. Total net gold weight 31.2g (all stones removed).",
            "listing_url": "https://www.ebay.co.uk/itm/000000000102",
            "image_url": "/icons/gold-scrap.svg",
            "category": "Scrap Gold",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 610.00,
            "shipping_native": 6.95,
            "explicit_carat": "9ct",
            "explicit_weight_g": 31.20,
        },
        {
            "external_listing_id": "SIM-UK-SOVEREIGN-03",
            "seller_or_house": "chelsea_coin_cabinet",
            "title": "1912 George V Full Gold Sovereign Coin 22ct 7.98g",
            "description": "1912 London Mint Full Gold Sovereign. 22ct gold (916.7 fineness), gross weight 7.98g, fine gold 7.32g. Clean VF condition.",
            "listing_url": "https://www.ebay.co.uk/itm/000000000103",
            "image_url": "/icons/gold-coin.svg",
            "category": "Gold Coins",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 395.00,
            "shipping_native": 7.50,
            "explicit_carat": "22ct",
            "explicit_weight_g": 7.98,
        },
        {
            "external_listing_id": "SIM-UK-22CT-BANGLE-04",
            "seller_or_house": "leicester_bullion_loft",
            "title": "22ct Indian Gold Kara Bangle Stamped 916 - 19.5g",
            "description": "Traditional solid 22ct gold bangle hallmarked 916. Total weight 19.5 grams, plain polished finish without stones.",
            "listing_url": "https://www.ebay.co.uk/itm/000000000104",
            "image_url": "/icons/gold-bangle.svg",
            "category": "Bangles",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 995.00,
            "shipping_native": 9.00,
        },
        {
            "external_listing_id": "SIM-UK-PLATED-TRAP-05",
            "seller_or_house": "fashion_chains_direct",
            "title": "18ct Gold Heavy Curb Chain 52g Luxury Finish",
            "description": "Chunky mens curb chain 52g weight. Stamped 18k GP (heavy gold plated over jewellers brass core).",
            "listing_url": "https://www.ebay.co.uk/itm/000000000105",
            "image_url": "/icons/gold-chain.svg",
            "category": "Chains",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 85.00,
            "shipping_native": 4.99,
        },
        {
            "external_listing_id": "SIM-UK-GEMSTONE-RING-06",
            "seller_or_house": "cotswold_antiques",
            "title": "18ct Gold Sapphire & Diamond Cluster Ring 750 Hallmark 6.8g",
            "description": "Antique 18ct gold ring set with central blue sapphire and surround of old-cut diamonds. Gross weight 6.8 grams including stones.",
            "listing_url": "https://www.ebay.co.uk/itm/000000000106",
            "image_url": "/icons/gold-ring.svg",
            "category": "Rings",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 210.00,
            "shipping_native": 7.50,
        },
        {
            "external_listing_id": "SIM-UK-MISSING-WT-07",
            "seller_or_house": "cornwall_estate_finds",
            "title": "14ct Gold Vintage Figaro Necklace Estate Find",
            "description": "Nice vintage 14k (585) yellow gold necklace 18 inches long, inherited estate item, no scales available to weigh.",
            "listing_url": "https://www.ebay.co.uk/itm/000000000107",
            "image_url": "/icons/gold-chain.svg",
            "category": "Necklaces",
            "availability_status": "active",
            "native_currency": "GBP",
            "ask_price_native": 195.00,
            "shipping_native": 5.00,
        },
    ]
