from __future__ import annotations

import json
import random
from datetime import datetime, timedelta, timezone
from sqlalchemy.orm import Session

from app.database import Base, engine
from app.models import MetalRateHistory, Refiner, RefinerPayoutRule, Source, SystemSetting, User
from app.security import hash_password, set_setting
from app.services.connectors.pipeline import ingest_batch, run_poll_cycle
from app.services.pricing import store_snapshot


def ensure_seeded(db: Session) -> dict:
    Base.metadata.create_all(bind=engine)
    seeded: list[str] = []

    if db.query(User).count() == 0:
        db.add_all([
            User(
                name="YourGold2Cash Admin",
                email="admin@wingmedia.local",
                password_hash=hash_password("WingAdmin!2026"),
                role="admin",
                is_active=True,
            ),
            User(
                name="YourGold2Cash Staff",
                email="staff@wingmedia.local",
                password_hash=hash_password("WingStaff!2026"),
                role="staff",
                is_active=True,
            ),
        ])
        db.commit()
        seeded.append("users")

    if db.query(SystemSetting).count() == 0:
        defaults = [
            ("metals_provider", "simulator", False, "string", "Active metals provider (metalpriceapi | goldapi | simulator)"),
            ("pricing_refresh_seconds", "300", False, "number", "Refresh interval in seconds (60s requires eligible API plan)"),
            ("metalpriceapi_key", "", True, "string", "MetalpriceAPI secret key"),
            ("goldapi_key", "", True, "string", "GoldAPI.io secret access token"),
            ("exchangerate_api_key", "", True, "string", "Optional ExchangeRate-API key"),
            ("ebay_environment", "sandbox", False, "string", "eBay Browse environment (sandbox | production)"),
            ("ebay_client_id", "", True, "string", "eBay OAuth Client ID"),
            ("ebay_client_secret", "", True, "string", "eBay OAuth Client Secret"),
            ("min_profit_gbp", "50", False, "number", "Minimum net profit (GBP) to qualify for alerts"),
            ("min_margin_pct", "20", False, "number", "Minimum return/margin (%) to qualify for alerts"),
            ("default_refiner_payout_pct", "96.5", False, "number", "Fallback refiner payout %"),
            ("default_testing_fee_gbp", "0", False, "number", "Default XRF/acid testing fee (GBP)"),
            ("alert_exclude_manual_review", "1", False, "boolean", "Exclude manual_review and plated items from auto-alerts"),
            ("telegram_enabled", "1", False, "boolean", "Enable Telegram Bot alerts"),
            ("telegram_bot_token", "", True, "string", "Telegram Bot API Token"),
            ("telegram_chat_id", "", False, "string", "Target Telegram Chat / Channel ID"),
            ("openai_enrichment_enabled", "0", False, "boolean", "Optional OpenAI extraction for ambiguous listings"),
            ("openai_model", "gpt-4o-mini", False, "string", "OpenAI model"),
            ("openai_api_key", "", True, "string", "OpenAI API key"),
        ]
        for k, v, sec, vt, desc in defaults:
            set_setting(db, k, v, None, sec, vt, desc)
        seeded.append("system_settings")

    if db.query(Refiner).count() == 0:
        r1 = Refiner(
            name="UK Bullion & Assay Refiners Ltd",
            code="uk_bullion_assay",
            is_default=True,
            is_active=True,
            notes="Primary Birmingham Jewellery Quarter bullion refiner payout schedule.",
        )
        r2 = Refiner(
            name="Hatton Garden Scrap Trade Desk",
            code="hatton_scrap",
            is_default=False,
            is_active=True,
            notes="Same-day London trade counter payout schedule.",
        )
        db.add_all([r1, r2])
        db.flush()

        rules = [
            (r1.id, "XAU", "9ct", 95.5, 0.0),
            (r1.id, "XAU", "14ct", 96.5, 0.0),
            (r1.id, "XAU", "18ct", 97.2, 0.0),
            (r1.id, "XAU", "21ct", 97.5, 0.0),
            (r1.id, "XAU", "22ct", 98.0, 0.0),
            (r1.id, "XAU", "24ct", 98.5, 0.0),
            (r1.id, "XAG", "ALL", 92.0, 0.0),
            (r1.id, "XPT", "ALL", 93.5, 0.0),
            (r1.id, "XPD", "ALL", 91.0, 0.0),
            (r2.id, "XAU", "9ct", 94.5, 5.0),
            (r2.id, "XAU", "14ct", 95.5, 5.0),
            (r2.id, "XAU", "18ct", 96.5, 5.0),
            (r2.id, "XAU", "21ct", 96.8, 5.0),
            (r2.id, "XAU", "22ct", 97.2, 5.0),
            (r2.id, "XAU", "24ct", 97.8, 5.0),
        ]
        for rid, metal, carat, pct, fee in rules:
            db.add(RefinerPayoutRule(refiner_id=rid, metal=metal, carat=carat, payout_pct=pct, testing_fee_gbp=fee))
        db.commit()
        seeded.append("refiners")

    if db.query(Source).count() == 0:
        default_terms = json.dumps([
            "9ct scrap gold", "9ct gold 375", "14ct gold 585", "18ct gold 750",
            "22ct gold 916", "24ct gold 999", "gold sovereign coin", "krugerrand gold",
        ])
        sources_data = [
            ("ebay_uk", "eBay UK (Browse API)", "https://www.ebay.co.uk/", "UK", "official_api", "approved", True, default_terms, 60, 0.0, 0.0,
             "Official eBay Buy Browse API (EBAY_GB). Runs Simulator feed until Client ID & Secret are entered."),
            ("ebay_us", "eBay US (Browse API)", "https://www.ebay.com/", "US", "official_api", "approved", True, json.dumps(["14k gold chain", "18k gold scrap", "krugerrand gold coin"]), 60, 0.0, 0.0,
             "Official eBay Buy Browse API (EBAY_US) with automatic USD to GBP FX conversion."),
            ("playwright_authorised", "Playwright Authorised Catalogue (Chromium)", "http://localhost:3000", "UK", "playwright_authorized", "approved", True, json.dumps(["estate jewellery", "gold lot"]), 20, 15.0, 20.0,
             "Python Playwright headless Chromium collector for expressly authorised partner catalogues & robots-compliant sources."),
            ("partner_feed", "Approved Partner Auction Feed (CSV/JSON)", "http://localhost:3000", "UK", "partner_feed", "approved", True, json.dumps(["auction lot", "estate jewellery"]), 120, 15.0, 20.0,
             "Direct authorised partner JSON/CSV catalogue ingestion supporting buyer premium % and VAT on premium."),
            ("invaluable", "Invaluable", "https://www.invaluable.com/", "GLOBAL", "partner_feed", "partner_required", False, default_terms, 30, 22.0, 20.0,
             "Partner onboarding / software partner API approval required; not an open public API."),
            ("the_saleroom", "The Saleroom", "https://www.the-saleroom.com/", "UK", "candidate_restricted", "pending_approval", False, default_terms, 20, 20.0, 20.0,
             "Candidate auction source. No public API verified; request written partnership before enabling."),
            ("easy_live_auction", "Easy Live Auction", "https://www.easyliveauction.com/", "UK", "candidate_restricted", "restricted_by_terms", False, default_terms, 15, 18.0, 20.0,
             "Site usage terms expressly prohibit systematic/automated collection without written consent. Playwright scraping disabled."),
            ("liveauctioneers", "LiveAuctioneers", "https://www.liveauctioneers.com/", "US", "candidate_restricted", "restricted_by_terms", False, default_terms, 15, 22.0, 0.0,
             "Terms prohibit robots, spiders, scrapers and automated access without express written permission. Scraping disabled."),
            ("ebid", "eBid", "https://www.ebid.net/", "UK", "candidate_restricted", "pending_approval", False, default_terms, 20, 0.0, 0.0,
             "Potential marketplace source. Public API and automated collection permission unverified; awaiting written confirmation."),
            ("estatesales", "EstateSales.net", "https://www.estatesales.net/", "US", "candidate_restricted", "restricted_by_terms", False, default_terms, 15, 0.0, 0.0,
             "Published terms restrict automated tools and commercial collection. Do not scrape without written authorisation."),
            ("proxibid", "Proxibid", "https://www.proxibid.com/", "US", "candidate_restricted", "pending_approval", False, default_terms, 20, 18.0, 0.0,
             "Potential auction source. Request commercial integration/data agreement before activating."),
            ("bidspirit", "BidSpirit", "https://www.bidspirit.com/", "GLOBAL", "candidate_restricted", "pending_approval", False, default_terms, 20, 20.0, 20.0,
             "Potential auction source. Request written approval / API documentation before integration."),
            ("facebook_marketplace", "Facebook Marketplace (Meta Partner API)", "https://developers.facebook.com/docs/marketplace/partnerships/itemAPI/", "UK", "candidate_restricted", "partner_required", False, default_terms, 30, 0.0, 0.0,
             "Meta Marketplace Partner Item API requires partner eligibility approval; ordinary scraping is excluded."),
        ]
        for code, name, url, country, itype, pstat, enabled, terms, rpm, prem, tax, notes in sources_data:
            db.add(Source(
                code=code, name=name, website_url=url, country_site=country,
                integration_type=itype, permission_status=pstat, is_enabled=enabled,
                search_terms_json=terms, rate_limit_rpm=rpm, default_buyer_premium_pct=prem,
                default_tax_pct=tax, compliance_notes=notes,
            ))
        db.commit()
        seeded.append("sources")

    if db.query(MetalRateHistory).count() == 0:
        xau, xag, xpt, xpd, usd, eur = 2902.0, 35.80, 1048.0, 742.0, 1.2980, 1.1930
        now = datetime.now(timezone.utc)
        for i in range(24, -1, -1):
            ts = now - timedelta(hours=i * 2)
            xau += random.uniform(-6.5, 7.2)
            xag += random.uniform(-0.22, 0.25)
            xpt += random.uniform(-4.0, 4.4)
            xpd += random.uniform(-3.5, 3.8)
            usd += random.uniform(-0.0008, 0.0008)
            eur += random.uniform(-0.0007, 0.0007)
            store_snapshot(
                db,
                "Simulator Feed",
                {"xau_gbp_oz": xau, "xag_gbp_oz": xag, "xpt_gbp_oz": xpt, "xpd_gbp_oz": xpd, "gbp_usd": usd, "gbp_eur": eur},
                is_simulated=True,
                status="ok",
                fetched_at=ts,
            )
        seeded.append("metal_rate_history")

    if db.query(Source).count() > 0 and db.query(Source).filter(Source.last_status == "never").count() == db.query(Source).count():
        # Run initial simulator + Playwright fixture seed
        for src in db.query(Source).filter(Source.code.in_(["ebay_uk", "ebay_us"])).all():
            from app.services.connectors.pipeline import run_single_source
            run_single_source(db, src, None, "simulator")
        partner = db.query(Source).filter(Source.code == "partner_feed").first()
        if partner:
            ingest_batch(db, partner, [
                {
                    "external_listing_id": "LOT-2026-441",
                    "lot_number": "441",
                    "seller_or_house": "Regional Fine Art & Estate Auctioneers",
                    "title": "Lot 441: 18ct Gold Heavy Belcher Chain & Sovereign T-Bar, 32.4g",
                    "description": "Estate clearance lot: 18ct yellow gold belcher link chain with hallmarked 750 swivel clasp. Gross and net gold weight 32.4 grams.",
                    "listing_url": "http://localhost:3000#lot-441",
                    "image_url": "/icons/gold-chain.svg",
                    "category": "Auction Catalogue",
                    "availability_status": "active",
                    "native_currency": "GBP",
                    "ask_price_native": 1120.00,
                    "shipping_native": 15.00,
                    "buyer_premium_native": 168.00,
                    "taxes_native": 33.60,
                    "explicit_carat": "18ct",
                    "explicit_weight_g": 32.40,
                },
                {
                    "external_listing_id": "LOT-2026-488",
                    "lot_number": "488",
                    "seller_or_house": "Mayfair Probate Auction Partners",
                    "title": "Lot 488: Mixed Tray of 9ct & 14ct Gold Rings & Brooches, 28.0g",
                    "description": "Probate estate tray containing mixed 9ct (375) and 14ct (585) items, several set with cameos and seed pearls. Total gross tray weight 28.0g.",
                    "listing_url": "http://localhost:3000#lot-488",
                    "image_url": "/icons/gold-ring.svg",
                    "category": "Auction Catalogue",
                    "availability_status": "active",
                    "native_currency": "GBP",
                    "ask_price_native": 420.00,
                    "shipping_native": 14.00,
                    "buyer_premium_native": 63.00,
                    "taxes_native": 12.60,
                },
            ])
        seeded.append("listings")

    return {"ok": True, "seeded": seeded}
