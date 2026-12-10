# Clean shutdown of Wing Media dev processes
$PgBin = "C:\Users\pc\postgresql-17\pgsql\bin"
$PgData = "C:\Users\pc\postgresql-17\data"

Get-Process uvicorn, celery, node, redis-server -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
if (Test-Path "$PgBin\pg_ctl.exe") {
    & "$PgBin\pg_ctl.exe" -D $PgData stop -m fast 2>$null
}
Write-Host "Stopped Wing Media services." -ForegroundColor Cyan
