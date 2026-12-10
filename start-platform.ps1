# YourGold2Cash — The Gold Exchange (https://codeenvironment.xyz/gold2cash/)
# Full-Stack Gold Arbitrage & Metals Pricing Platform Launcher

$ErrorActionPreference = "Continue"
$Root = Split-Path -Parent $MyInvocation.MyCommand.Path
$PgBin = "C:\Users\pc\postgresql-17\pgsql\bin"
$PgData = "C:\Users\pc\postgresql-17\data"
$RedisExe = (Get-ChildItem "$env:LOCALAPPDATA\Microsoft\WinGet\Packages\taizod1024*" -Recurse -Filter "redis-server.exe" -ErrorAction SilentlyContinue | Select-Object -First 1).FullName
$VenvPy = Join-Path $Root "backend\.venv\Scripts\python.exe"
$VenvCelery = Join-Path $Root "backend\.venv\Scripts\celery.exe"
$VenvUvicorn = Join-Path $Root "backend\.venv\Scripts\uvicorn.exe"
$NodeDir = "C:\Program Files\nodejs"

Write-Host "1. Starting PostgreSQL 17..." -ForegroundColor Yellow
if (-not (Get-Process postgres -ErrorAction SilentlyContinue)) {
    Start-Process -FilePath "$PgBin\pg_ctl.exe" -ArgumentList "-D `"$PgData`" -l `"C:\Users\pc\postgresql-17\pg.log`" start" -WindowStyle Hidden
    Start-Sleep -Seconds 2
}

Write-Host "2. Starting Redis 8..." -ForegroundColor Yellow
if ($RedisExe -and -not (Get-Process redis-server -ErrorAction SilentlyContinue)) {
    Start-Process -FilePath $RedisExe -ArgumentList "--port 6379 --bind 127.0.0.1" -WindowStyle Hidden
    Start-Sleep -Seconds 1
}

Write-Host "3. Starting Celery Worker (Redis Broker)..." -ForegroundColor Yellow
$WorkerRunning = Get-CimInstance Win32_Process -Filter "Name='python.exe' or Name='celery.exe'" -ErrorAction SilentlyContinue |
    Where-Object { $_.CommandLine -like "*app.workers.celery_app*worker*" }
if (-not $WorkerRunning) {
    Start-Process -FilePath $VenvCelery -ArgumentList "-A app.workers.celery_app worker --loglevel=info --pool=solo" -WorkingDirectory (Join-Path $Root "backend")
}

Write-Host "4. Starting Celery Beat Scheduler..." -ForegroundColor Yellow
$BeatRunning = Get-CimInstance Win32_Process -Filter "Name='python.exe' or Name='celery.exe'" -ErrorAction SilentlyContinue |
    Where-Object { $_.CommandLine -like "*app.workers.celery_app*beat*" }
if (-not $BeatRunning) {
    Start-Process -FilePath $VenvCelery -ArgumentList "-A app.workers.celery_app beat --loglevel=info" -WorkingDirectory (Join-Path $Root "backend")
}

Write-Host "5. Starting Python FastAPI Backend (http://127.0.0.1:8000)..." -ForegroundColor Yellow
$ApiListening = Get-NetTCPConnection -LocalPort 8000 -State Listen -ErrorAction SilentlyContinue
if (-not $ApiListening) {
    Start-Process -FilePath $VenvUvicorn -ArgumentList "app.main:app --host 127.0.0.1 --port 8000" -WorkingDirectory (Join-Path $Root "backend")
}

Write-Host "6. Starting React / Next.js Dashboard (http://localhost:3000)..." -ForegroundColor Yellow
$env:PATH = "$NodeDir;" + $env:PATH
$WebListening = Get-NetTCPConnection -LocalPort 3000 -State Listen -ErrorAction SilentlyContinue
if (-not $WebListening) {
    Start-Process -FilePath "$NodeDir\npm.cmd" -ArgumentList "run dev" -WorkingDirectory (Join-Path $Root "frontend")
}

Write-Host "`nAll services launched!" -ForegroundColor Green
Write-Host "  Dashboard : http://localhost:3000"
Write-Host "  FastAPI   : http://127.0.0.1:8000/docs"
Write-Host "  Admin     : admin@wingmedia.local / WingAdmin!2026"
