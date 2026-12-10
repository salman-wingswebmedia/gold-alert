# AurumDesk — Gold Jewellery Arbitrage Alert & Dynamic Metals Pricing Platform

Private, staff-only web platform built for XAMPP (`PHP 8.2` + `MariaDB`) implementing both connected modules from the **Gold Jewellery Arbitrage Alert & Dynamic Metals Pricing Platform** proposal.

## Quick Access (XAMPP Localhost)

- **URL:** `http://localhost/gold-alert/`
- **Database:** MariaDB `gold_alert` (auto-created & seeded on first visit or via `php install.php`)
- **Demo Accounts:**
  - **Admin:** `admin@aurumdesk.local` / `AurumAdmin!2026`
  - **Staff:** `staff@aurumdesk.local` / `AurumStaff!2026`

> **Security Tip:** Sign in as Admin, open **Security / 2FA** in the sidebar to scan the locally generated TOTP Authenticator QR code (Google Authenticator / Authy), and update default passwords before external deployment.

## Implemented Modules

1. **Module A — Gold Jewellery Arbitrage Alert Engine**
   - Purity/fineness extraction (`9ct/375`, `14ct/585`, `18ct/750`, `21ct/875`, `22ct/916`, `24ct/999`, `Sovereign`, `Krugerrand`) and weight conversion (`g`, `dwt`, `ozt`).
   - Built-in compliance & assay controls: flags plated/filled/rolled-gold/GP/GF/HGE/vermeil items (`is_plated_suspect`), flags non-gold/gemstone components (while ignoring `"diamond-cut"` finish), treats title-only purities cautiously (`manual_review`), and preserves text evidence snippets.
   - Exact profit & margin valuation (`fine gold × live 24ct spot × refiner payout % − ask − shipping − buyer premium − taxes − testing/other costs`).
   - Deduplication (`dedup_hash` + `(source_id, external_listing_id)`) and audited manual assay overrides (`deal_overrides` + `audit_logs`).

2. **Module B — Dynamic Metals & FX Pricing Engine**
   - Tracks `XAU`, `XAG`, `XPT`, `XPD` in `GBP` (per troy ounce and per gram) plus `GBP/USD` and `GBP/EUR`.
   - Automatic `9ct`, `14ct`, `18ct`, `21ct`, `22ct`, and `24ct` gold breakdown, timestamped snapshot history, rate age monitoring, and fallback status reporting.
   - Supports **MetalpriceAPI**, **GoldAPI.io** (+ optional ExchangeRate-API), and built-in **Simulator Feed**.

3. **Marketplace Sources, Connectors & Alerts**
   - Official **eBay Buy Browse API** (`EBAY_GB` & `EBAY_US` with OAuth2 + Sandbox/Production + Simulator fallback).
   - **Approved Partner Feed Importer** (CSV & JSON catalogue ingestion with buyer premium % and VAT).
   - **Source Compliance Registry** tracking all candidate auction/marketplace sources (`Invaluable`, `The Saleroom`, `Easy Live Auction`, `LiveAuctioneers`, `eBid`, `EstateSales.net`, `Proxibid`, `BidSpirit`, `Facebook Marketplace`) and blocking unauthorized scraping of terms-restricted sites.
   - **Telegram Bot API** notifications (+ optional WhatsApp Cloud API & Twilio SMS hooks).

4. **Background Worker (Windows Task Scheduler / Cron)**
   ```powershell
   C:\xampp\php\php.exe C:\xampp\htdocs\gold-alert\worker.php
   ```
   Or via HTTP token (`config/.env` -> `WORKER_TOKEN`):
   ```
   http://localhost/gold-alert/worker.php?token=aurum-worker-local-token
   ```
