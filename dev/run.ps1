# ============================================================
#  run.ps1 — Start the app locally against the DEV database (Windows PowerShell)
#  Location : dev\run.ps1
#  Usage    : .\dev\run.ps1 [-Port 8080]
#             If PowerShell refuses to run scripts, use instead:
#             powershell -ExecutionPolicy Bypass -File .\dev\run.ps1
#
#  Same job as dev/run.sh, which is a bash script and cannot run in PowerShell.
#  PHP's built-in web server (`php -S`) is enough for development; IIS is not
#  needed. Two environment variables redirect the code to the dev environment
#  instead of the production paths:
#
#    GESTIONALE_ROOT         folder holding db.env and gestionale.env
#    GESTIONALE_CONFIG_JSON  where bUI.php reads/writes config2.json
#
#  The server runs in this window until you press Ctrl+C. Open another
#  PowerShell window for other commands.
#  Then open http://localhost:<port>/php/login.php  (dev / dev-password)
# ============================================================
param([int]$Port = 8080)

$ErrorActionPreference = 'Stop'

$Repo  = Split-Path -Parent $PSScriptRoot          # the folder above dev\
$Root  = Join-Path $Repo 'dev\.root'
$DbEnv = Join-Path $Root 'db.env'

if (-not (Test-Path $DbEnv)) {
    Write-Error 'Dev environment not set up: dev\.root\db.env is missing (dev/setup.sh creates it).'
    exit 1
}

# Safety: the dev db.env must point at this machine and a *_dev database.
$lines = Get-Content $DbEnv
$hostOk = $lines | Where-Object { $_ -match '^DB_HOST=localhost\s*$' }
$nameOk = $lines | Where-Object { $_ -match '^DB_NAME=.*_dev\s*$' }
if (-not $hostOk -or -not $nameOk) {
    Write-Error 'Refusing to start: dev\.root\db.env does not point at a local *_dev database.'
    exit 1
}

$env:GESTIONALE_ROOT        = $Root
$env:GESTIONALE_CONFIG_JSON = Join-Path $Root 'reservations\app\config2.json'
# main/api/auto_assign.php refuses plain http (production is https only). The dev server is http, so this
# variable lifts that one check. It exists only in this script, never in production.
$env:GESTIONALE_DEV_ALLOW_HTTP = '1'

Write-Host "Serving $Repo\main on http://localhost:$Port/php/login.php  (Ctrl+C to stop)"
& php -S "localhost:$Port" -t (Join-Path $Repo 'main') (Join-Path $Repo 'dev\router.php')
