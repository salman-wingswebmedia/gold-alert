from __future__ import annotations

import pytest
from fastapi.testclient import TestClient

from app.database import SessionLocal
from app.main import app
from app.security import decrypt_secret, encrypt_secret, generate_totp_secret, is_ip_allowed, render_qr_svg, sanitize_url, verify_totp
from app.services.calculator import calculate_deal, meets_alert_threshold
from app.services.connectors.playwright_scraper import run_playwright_collection
from app.services.parser import parse_listing
from app.services.seeder import ensure_seeded
import pyotp


@pytest.fixture(scope="session", autouse=True)
def setup_database():
    db = SessionLocal()
    ensure_seeded(db)
    db.close()


@pytest.fixture(scope="module")
def client():
    with TestClient(app) as c:
        yield c


def test_security_helpers():
    enc = encrypt_secret("secret-metal-key-999")
    assert enc.startswith("v1:")
    assert decrypt_secret(enc) == "secret-metal-key-999"
    assert is_ip_allowed("192.168.1.44", "10.0.0.1, 192.168.1.0/24")
    assert not is_ip_allowed("192.168.2.44", "10.0.0.1, 192.168.1.0/24")
    assert sanitize_url("javascript:alert(1)") is None
    assert sanitize_url("https://www.ebay.co.uk/itm/123") == "https://www.ebay.co.uk/itm/123"

    sec = generate_totp_secret()
    code = pyotp.TOTP(sec).now()
    assert verify_totp(sec, code)
    assert not verify_totp(sec, "000000") or code == "000000"
    svg = render_qr_svg(f"otpauth://totp/Wing%20Media:test@local?secret={sec}")
    assert "<svg" in svg


def test_parser_and_calculator():
    p1 = parse_listing({"title": "Solid 18ct Gold Curb Chain", "description": "Birmingham 750 hallmark, weight 24.6g."})
    assert p1["stated_carat"] == "18ct"
    assert abs(p1["net_gold_weight_g"] - 24.6) < 0.01
    assert p1["confidence_status"] == "parsed"
    assert not p1["is_plated_suspect"]

    p2 = parse_listing({"title": "18ct Gold Heavy Curb Chain 52g", "description": "Stamped 18k GP heavy gold plated."})
    assert p2["is_plated_suspect"] is True
    assert p2["confidence_status"] == "manual_review"

    p3 = parse_listing({"title": "18ct Sapphire & Diamond Ring 6.8g", "description": "18ct ring with sapphire and diamonds, 6.8g."})
    assert p3["has_non_gold_components"] is True
    assert p3["confidence_status"] == "manual_review"

    p4 = parse_listing({"title": "Solid 14k Rope Chain 18.4g", "description": "Diamond-cut finish, stamped 585, weight 18.4g, no stones."})
    assert not p4["has_non_gold_components"]
    assert p4["confidence_status"] == "parsed"

    p5 = parse_listing({"title": "14k Scrap Lot", "description": "585 solid gold, total weight 10 dwt."})
    assert abs(p5["net_gold_weight_g"] - 15.552) < 0.01

    p6 = parse_listing({"title": "18ct Gold Albert Watch Chain 21.8g", "description": "Stamped 750, clean gold weight 21.8g."})
    assert not p6["has_non_gold_components"]
    assert p6["confidence_status"] == "parsed"

    p7 = parse_listing({"title": "18K Gold Scrap with Stones ~ 8.80 Grams", "description": "All pieces 18K. Total weight includes stones."})
    assert p7["has_non_gold_components"] is True
    assert p7["confidence_status"] == "manual_review"

    p8 = parse_listing({"title": "14ct Gold Bracelet 24.7g", "description": "Stamped 585, weight 24.7g. MainStone: No Stone."})
    assert not p8["has_non_gold_components"]
    assert p8["confidence_status"] == "parsed"

    db = SessionLocal()
    try:
        class FakeRate:
            id = 1
            carat_24_gbp_g = 70.0
            gbp_usd = 1.25
            gbp_eur = 1.20

        calc = calculate_deal(db, {
            "native_currency": "GBP",
            "ask_price_native": 500.0,
            "shipping_native": 10.0,
            "testing_refining_cost_gbp": 5.0,
            "stated_carat": "18ct",
            "purity_fraction": 0.75,
            "net_gold_weight_g": 20.0,
            "refiner_payout_pct": 97.0,
            "is_plated_suspect": False,
        }, FakeRate())
        assert abs(calc["fine_gold_grams"] - 15.0) < 0.001
        assert abs(calc["melt_value_gbp"] - 1050.0) < 0.01
        assert abs(calc["estimated_payout_gbp"] - 1018.5) < 0.01
        assert abs(calc["estimated_profit_gbp"] - 503.5) < 0.01

        plated_calc = calculate_deal(db, {
            "native_currency": "GBP",
            "ask_price_native": 80.0,
            "stated_carat": "18ct",
            "purity_fraction": 0.75,
            "net_gold_weight_g": 50.0,
            "is_plated_suspect": True,
        }, FakeRate())
        assert plated_calc["estimated_profit_gbp"] is None
    finally:
        db.close()


def test_playwright_headless_chromium():
    res = run_playwright_collection("Playwright Test", use_demo_catalog=True, buyer_premium_pct=15.0, tax_pct=20.0)
    assert res["status"] == "success"
    assert len(res["listings"]) == 3
    assert res["listings"][0]["external_listing_id"] == "PW-LOT-701"


def test_api_health_auth_rbac_and_flows(client: TestClient):
    h = client.get("/api/health").json()
    assert h["postgresql"] is True
    assert h["redis"] is True

    # Unauthenticated blocked
    assert client.get("/api/deals").status_code == 401

    # Staff login & RBAC check
    r_staff = client.post("/api/auth/login", json={"email": "staff@wingmedia.local", "password": "WingStaff!2026"})
    assert r_staff.status_code == 200
    assert client.get("/api/users").status_code == 403
    client.post("/api/auth/logout")

    # Admin login
    r_admin = client.post("/api/auth/login", json={"email": "admin@wingmedia.local", "password": "WingAdmin!2026"})
    assert r_admin.status_code == 200

    ov = client.get("/api/dashboard/overview")
    assert ov.status_code == 200
    assert ov.json()["rate"]["xau_gbp_oz"] > 0

    deals_resp = client.get("/api/deals?page=1&page_size=5").json()
    deals = deals_resp["deals"]
    assert len(deals) == 5
    assert deals_resp["pagination"]["total"] >= 9
    assert deals_resp["pagination"]["page"] == 1
    assert deals_resp["pagination"]["has_next"] is True

    # Compliance check: Easy Live Auction blocked
    sources = client.get("/api/sources").json()["sources"]
    easy_live = next(s for s in sources if s["code"] == "easy_live_auction")
    blk = client.post(f"/api/sources/{easy_live['id']}/toggle", json={"is_enabled": True})
    assert blk.status_code == 400
    assert "Compliance Block" in blk.json()["detail"]

    # Playwright API endpoint test
    pw = client.post("/api/sources/playwright-run", json={"run_demo_catalog": True})
    assert pw.status_code == 200
    assert pw.json()["stats"]["fetched"] == 3

    # Manual override on non-plated deal (restored afterward so live DB deals stay intact)
    from app.models import DealOverride, Listing
    non_plated = next(d for d in deals if not d["is_plated_suspect"])
    snap_db = SessionLocal()
    orig_row = snap_db.get(Listing, non_plated["id"])
    orig_snapshot = {
        "stated_carat": orig_row.stated_carat,
        "fineness_mark": orig_row.fineness_mark,
        "purity_fraction": orig_row.purity_fraction,
        "gross_weight_g": orig_row.gross_weight_g,
        "stone_deduction_g": orig_row.stone_deduction_g,
        "net_gold_weight_g": orig_row.net_gold_weight_g,
        "confidence_status": orig_row.confidence_status,
        "is_manually_overridden": orig_row.is_manually_overridden,
        "refiner_payout_pct": orig_row.refiner_payout_pct,
    }
    snap_db.close()

    try:
        ovr = client.post(f"/api/deals/{non_plated['id']}/override", json={
            "stated_carat": "18ct",
            "gross_weight_g": 25.0,
            "stone_deduction_g": 0.4,
            "confidence_status": "explicit",
            "reason": "Pytest verification override",
        })
        assert ovr.status_code == 200
        assert abs(ovr.json()["deal"]["net_gold_weight_g"] - 24.6) < 0.01
    finally:
        restore_db = SessionLocal()
        try:
            row = restore_db.get(Listing, non_plated["id"])
            if row:
                for k, v in orig_snapshot.items():
                    setattr(row, k, v)
                calc = calculate_deal(restore_db, {
                    "native_currency": row.native_currency,
                    "ask_price_native": row.ask_price_native,
                    "shipping_native": row.shipping_native,
                    "buyer_premium_native": row.buyer_premium_native,
                    "taxes_native": row.taxes_native,
                    "testing_refining_cost_gbp": row.testing_refining_cost_gbp,
                    "other_costs_gbp": row.other_costs_gbp,
                    "stated_carat": row.stated_carat,
                    "purity_fraction": row.purity_fraction,
                    "net_gold_weight_g": row.net_gold_weight_g,
                    "is_plated_suspect": row.is_plated_suspect,
                    "refiner_id": row.refiner_id,
                })
                row.fine_gold_grams = calc["fine_gold_grams"]
                row.melt_value_gbp = calc["melt_value_gbp"]
                row.refiner_payout_pct = calc["refiner_payout_pct"]
                row.estimated_payout_gbp = calc["estimated_payout_gbp"]
                row.estimated_profit_gbp = calc["estimated_profit_gbp"]
                row.margin_pct = calc["margin_pct"]
            restore_db.query(DealOverride).filter(
                DealOverride.listing_id == non_plated["id"],
                DealOverride.reason == "Pytest verification override",
            ).delete()
            restore_db.commit()
        finally:
            restore_db.close()

    # MFA QR setup endpoint
    mfa = client.post("/api/auth/mfa/setup")
    assert mfa.status_code == 200
    assert "<svg" in mfa.json()["qr_svg"]

    # Quick calculator endpoint
    qc = client.post("/api/pricing/simulate-calc", json={
        "stated_carat": "22ct",
        "gross_weight_g": 10,
        "stone_deduction_g": 0,
        "ask_price": 450,
        "currency": "GBP",
    })
    assert qc.status_code == 200
    assert qc.json()["result"]["estimated_profit_gbp"] is not None

    # Browser password autofill protection on API key vault
    bad_key = client.post("/api/settings/integrations", json={"data": {"metalpriceapi_key": "WingAdmin!2026"}})
    assert bad_key.status_code == 422
    assert "autofill" in bad_key.json()["detail"].lower()
