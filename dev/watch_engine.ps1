# ============================================================
#  watch_engine.ps1 — Re-run the pitch engine every few seconds (DEV only, PowerShell)
#  Location : dev\watch_engine.ps1
#  Usage    : powershell -ExecutionPolicy Bypass -File .\dev\watch_engine.ps1 [-Seconds 5]
#             Stop with Ctrl+C. Run it in its own terminal, next to the one running dev\run.ps1.
#
#  Same job as dev/watch_engine.sh (see that file for the why). Each pass runs
#  `pitch_engine.php --write --changes-only` and prints only the interesting lines.
#  The engine refuses --write unless the database is local and named *_dev.
# ============================================================
param([int]$Seconds = 5)

$Repo   = Split-Path -Parent $PSScriptRoot
$Engine = Join-Path $Repo 'app\includes\pitch_engine.php'
$env:GESTIONALE_ROOT = Join-Path $Repo 'dev\.root'

Write-Host "Engine watcher: every $Seconds s. Ctrl+C to stop."
while ($true) {
    Write-Host ('--- ' + (Get-Date -Format 'HH:mm:ss'))
    & php $Engine --write --changes-only 2>&1 |
        Select-String -Pattern '^Frozen|NEW|MOVED|^Saved|^Refusing|FAILED|^Warnings|^  prenotazioni|^Length blocks|^Dates with no pitch|^  \d{2}/\d{2}/\d{4} ->' |
        ForEach-Object { $_.Line }
    Start-Sleep -Seconds $Seconds
}
