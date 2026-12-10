# Clean shutdown of YourGold2Cash dev processes
$PgBin = "C:\Users\pc\postgresql-17\pgsql\bin"
$PgData = "C:\Users\pc\postgresql-17\data"

Get-Process uvicorn, celery, node, redis-server -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
Get-CimInstance Win32_Process -Filter "Name='python.exe'" -ErrorAction SilentlyContinue |
    Where-Object { $_.CommandLine -like "*yourgold2cash\backend*" -or $_.CommandLine -like "*app.main:app*" -or $_.CommandLine -like "*app.workers.celery_app*" } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
if (Test-Path "$PgBin\pg_ctl.exe") {
    & "$PgBin\pg_ctl.exe" -D $PgData stop -m fast 2>$null
}
Write-Host "Stopped YourGold2Cash services." -ForegroundColor Cyan
