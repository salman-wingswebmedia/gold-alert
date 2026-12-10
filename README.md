# YourGold2Cash • The Gold Exchange — Gold Arbitrage & Dynamic Metals Pricing Platform

Platform tailored for **[YourGold2Cash / The Gold Exchange](https://codeenvironment.xyz/gold2cash/)** (`Gold Jewellery Arbitrage Alert & Dynamic Metals Pricing`):

| Layer | Technology | Location / Endpoint |
| --- | --- | --- |
| **Website / Dashboard** | React 19 + Next.js 15 + TypeScript + Tailwind CSS | [frontend/](frontend) (`http://localhost:3000`) |
| **Backend API** | Python 3.12 + FastAPI + SQLAlchemy 2 + Pydantic v2 | [backend/](backend) (`http://127.0.0.1:8000/docs`) |
| **Database** | PostgreSQL 17 (`gold_alert`) | `127.0.0.1:5432` |
| **Scraping** | Python Playwright (Headless Chromium + Compliance Gatekeeper) | [playwright_scraper.py](backend/app/services/connectors/playwright_scraper.py) |
| **Background Jobs** | Redis 8 + Celery Worker & Beat Scheduler | [celery_app.py](backend/app/workers/celery_app.py) |
| **Live Metals & FX** | MetalpriceAPI / GoldAPI.io (+ ExchangeRate-API & Simulator fallback) | [pricing.py](backend/app/services/pricing.py) |
| **Notifications** | Telegram Bot API (+ Simulator mode) | [alerts.py](backend/app/services/alerts.py) |
| **Login Security** | Bcrypt + HttpOnly JWT + TOTP 2FA QR + RBAC (Admin/Staff) + Audit Logs | [security.py](backend/app/security.py) |

> *Note:* The earlier PHP/MySQL XAMPP prototype is preserved in [legacy-php/](legacy-php).

## Quick Start

Run everything with one command (double-click `start-platform.bat` or run in terminal):
```powershell
.\start-platform.bat
```
Stop all services cleanly:
```powershell
.\stop-platform.bat
```

## Demo Credentials
- **Dashboard:** `http://localhost:3000`
- **Admin:** `admin@wingmedia.local` / `WingAdmin!2026`
- **Staff:** `staff@wingmedia.local` / `WingStaff!2026`

## Running Tests
```powershell
cd backend
.\.venv\Scripts\pytest.exe -v
```
