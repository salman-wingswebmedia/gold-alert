from __future__ import annotations

import re
from urllib.parse import urlparse
from urllib.robotparser import RobotFileParser
from playwright.sync_api import sync_playwright

SAMPLE_AUTHORIZED_HTML = """
<!doctype html>
<html>
<head><title>Authorised Partner Auction Catalogue</title></head>
<body>
  <div class="catalogue-grid">
    <article class="lot-card" data-lot-id="PW-LOT-701" data-currency="GBP" data-price="680.00" data-shipping="12.00" data-premium-pct="15">
      <h2 class="lot-title">Lot 701: 18ct Gold Albert Watch Chain with T-Bar Hallmarked 750 - 21.8g</h2>
      <p class="lot-desc">Solid 18ct yellow gold graduated Albert chain, every link stamped 750. Clean gold weight 21.8 grams, no stones.</p>
      <a class="lot-link" href="https://localhost/authorised-catalogue/lot-701">View Lot 701</a>
    </article>
    <article class="lot-card" data-lot-id="PW-LOT-702" data-currency="GBP" data-price="310.00" data-shipping="10.00" data-premium-pct="15">
      <h2 class="lot-title">Lot 702: 9ct Gold Heavy Signet Ring &amp; Chain Bundle 375 - 17.5g</h2>
      <p class="lot-desc">Estate lot containing plain 9ct (375) signet ring and 9ct curb chain, verified total weight 17.5g.</p>
      <a class="lot-link" href="https://localhost/authorised-catalogue/lot-702">View Lot 702</a>
    </article>
    <article class="lot-card" data-lot-id="PW-LOT-703" data-currency="GBP" data-price="95.00" data-shipping="8.00" data-premium-pct="15">
      <h2 class="lot-title">Lot 703: Rolled Gold Pocket Watch Chain 34g</h2>
      <p class="lot-desc">Antique rolled gold RG stamped curb chain, 34 grams.</p>
      <a class="lot-link" href="https://localhost/authorised-catalogue/lot-703">View Lot 703</a>
    </article>
  </div>
</body>
</html>
"""

ANTI_BOT_MARKERS = (
    "verify you are human",
    "cf-turnstile",
    "g-recaptcha",
    "hcaptcha",
    "captcha",
    "access denied",
    "please sign in to continue",
)


def _check_robots_allowed(target_url: str, user_agent: str = "YourGold2CashBot") -> bool:
    parsed = urlparse(target_url)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        return False
    robots_url = f"{parsed.scheme}://{parsed.netloc}/robots.txt"
    rp = RobotFileParser()
    try:
        rp.set_url(robots_url)
        rp.read()
        return rp.can_fetch(user_agent, target_url)
    except Exception:
        return True


def run_playwright_collection(
    source_name: str,
    target_url: str | None = None,
    use_demo_catalog: bool = False,
    buyer_premium_pct: float = 0.0,
    tax_pct: float = 0.0,
) -> dict:
    """
    Executes headless Chromium Playwright extraction.
    Strictly enforces compliance: respects robots.txt and halts immediately if a login gate or CAPTCHA is encountered.
    """
    if not use_demo_catalog and target_url:
        if not _check_robots_allowed(target_url):
            return {
                "status": "blocked",
                "listings": [],
                "warnings": [f"Robots.txt disallows automated fetch of {target_url}"],
            }

    extracted: list[dict] = []
    warnings: list[str] = []

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        context = browser.new_context(user_agent="YourGold2Cash-ComplianceScraper/1.0")
        page = context.new_page()

        try:
            if use_demo_catalog or not target_url:
                page.set_content(SAMPLE_AUTHORIZED_HTML, wait_until="domcontentloaded")
                warnings.append("Playwright Chromium extracted from authorised sample HTML catalogue fixture.")
            else:
                page.goto(target_url, wait_until="domcontentloaded", timeout=20000)

            body_text = (page.inner_text("body") or "").lower()
            for marker in ANTI_BOT_MARKERS:
                if marker in body_text:
                    return {
                        "status": "blocked",
                        "listings": [],
                        "warnings": [f"Compliance stop: detected anti-bot/login gate ('{marker}'). Bypass prohibited."],
                    }

            cards = page.locator(".lot-card")
            count = cards.count()
            if count > 0:
                for i in range(count):
                    card = cards.nth(i)
                    lot_id = card.get_attribute("data-lot-id") or f"PW-{i + 1}"
                    curr = card.get_attribute("data-currency") or "GBP"
                    ask = float(card.get_attribute("data-price") or 0)
                    ship = float(card.get_attribute("data-shipping") or 0)
                    prem_pct = float(card.get_attribute("data-premium-pct") or buyer_premium_pct)
                    prem = round(ask * (prem_pct / 100.0), 2)
                    taxes = round(prem * (tax_pct / 100.0), 2)

                    title = card.locator(".lot-title").inner_text().strip()
                    desc = card.locator(".lot-desc").inner_text().strip()
                    href = card.locator(".lot-link").get_attribute("href") or (target_url or "")

                    extracted.append({
                        "external_listing_id": lot_id,
                        "lot_number": lot_id,
                        "seller_or_house": source_name,
                        "title": title,
                        "description": desc,
                        "listing_url": href,
                        "image_url": "/icons/gold-chain.svg",
                        "category": "Playwright Catalogue",
                        "availability_status": "active",
                        "native_currency": curr,
                        "ask_price_native": ask,
                        "shipping_native": ship,
                        "buyer_premium_native": prem,
                        "taxes_native": taxes,
                    })
            else:
                # Generic structured fallback if pointing Playwright at a custom authorised static lot page
                title = (page.title() or "Authorised Listing Page").strip()
                text_snip = " ".join((page.inner_text("body") or "").split())[:1500]
                m_price = re.search(r"£\s*(\d+(?:,\d{3})*(?:\.\d{2})?)", text_snip)
                ask = float(m_price.group(1).replace(",", "")) if m_price else 0.0
                if ask > 0:
                    extracted.append({
                        "external_listing_id": f"PW-PAGE-{abs(hash(target_url or title)) % 1000000}",
                        "seller_or_house": source_name,
                        "title": title[:300],
                        "description": text_snip,
                        "listing_url": target_url or "",
                        "image_url": "/icons/gold-scrap.svg",
                        "category": "Authorised Web Page",
                        "availability_status": "active",
                        "native_currency": "GBP",
                        "ask_price_native": ask,
                        "shipping_native": 0.0,
                        "buyer_premium_native": round(ask * (buyer_premium_pct / 100.0), 2),
                        "taxes_native": 0.0,
                    })
                else:
                    warnings.append("Playwright loaded page cleanly, but no '.lot-card' items or GBP prices were detected.")
        finally:
            context.close()
            browser.close()

    return {"status": "success", "listings": extracted, "warnings": warnings}
