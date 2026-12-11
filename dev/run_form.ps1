# ============================================================
#  run_form.ps1 — Serve the PUBLIC booking form locally, on the DEV blocks (Windows PowerShell)
#  Location : dev\run_form.ps1
#  Usage    : .\dev\run_form.ps1 [-Port 8081] [-Reservations <path to the reservations repository>]
#             If PowerShell refuses to run scripts, use instead:
#             powershell -ExecutionPolicy Bypass -File .\dev\run_form.ps1
#
#  Same job as dev/run_form.sh (see there for the why). dev\run.ps1 serves only the Gestionale app; the
#  booking form lives in the other repository and needs only config2.php, which reads config2.json.
#  This starts PHP's built-in server on reservations\main and points config2.php at the dev copy of
#  config2.json (the one the engine writes and Blocco Date edits) with RESERVATIONS_CONFIG_JSON.
#
#  The server runs in this window until you press Ctrl+C: use another window for other commands.
#  Then open http://localhost:<port>/new_one3.html
# ============================================================
param(
    [int]$Port = 8081,
    [string]$Reservations = ''
)

$ErrorActionPreference = 'Stop'

$Repo = Split-Path -Parent $PSScriptRoot
if ($Reservations -eq '') { $Reservations = Join-Path (Split-Path -Parent $Repo) 'reservations' }
$Form   = Join-Path $Reservations 'main\new_one3.html'
$Config = Join-Path $Repo 'dev\.root\reservations\app\config2.json'

if (-not (Test-Path $Form))   { Write-Error "Cannot find $Form. Pass the folder of the reservations repository with -Reservations."; exit 1 }
if (-not (Test-Path $Config)) { Write-Error "Dev environment not set up: $Config is missing (dev/setup.sh creates it)."; exit 1 }

$env:RESERVATIONS_CONFIG_JSON = $Config

Write-Host "Serving $Reservations\main on http://localhost:$Port/new_one3.html  (blocks from $Config)  (Ctrl+C to stop)"
& php -S "localhost:$Port" -t (Join-Path $Reservations 'main')
