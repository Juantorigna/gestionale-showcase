# ============================================================
#  setup.ps1 - Create (or reset) the local DEV environment (Windows PowerShell)
#  Location : dev\setup.ps1
#  Usage    : .\dev\setup.ps1                 create what is missing, keep existing data
#             .\dev\setup.ps1 -Reset          drop the dev database and rebuild it
#             .\dev\setup.ps1 -BillingTest    also load dev\billing_dryrun.sql
#             .\dev\setup.ps1 -DbClient <path>  use this mariadb.exe / mysql.exe
#             If PowerShell refuses to run scripts, use instead:
#             powershell -ExecutionPolicy Bypass -File .\dev\setup.ps1
#
#  Same job as dev/setup.sh (bash), step for step:
#    1. Finds mariadb.exe and php.exe and checks the MariaDB server answers.
#    2. Creates the database `gestionale_dev` and a user `gestionale_dev`
#       that can access ONLY that database.
#    3. Loads the table definitions from schema.sql.
#    4. Fills the tables with fake data (dev\seed.php).
#    5. Writes the dev "domain root" folder dev\.root\ holding db.env,
#       gestionale.env and a copy of config2.json (git-ignored).
#
#  Requirements: PHP 8.x for Windows (pdo_mysql + mbstring enabled in
#  php.ini) and MariaDB for Windows, both on this PC.
#  It never contacts production: every address below is localhost.
# ============================================================
param(
    [switch]$Reset,
    [switch]$BillingTest,
    # Full path to mariadb.exe or mysql.exe, when the script cannot find it,
    # e.g. -DbClient 'C:\xampp\mysql\bin\mysql.exe'
    [string]$DbClient = ''
)

$ErrorActionPreference = 'Stop'

$Repo   = Split-Path -Parent $PSScriptRoot        # the folder above dev\
$Root   = Join-Path $Repo 'dev\.root'
$DbName = 'gestionale_dev'
$DbUser = 'gestionale_dev'
$DevLoginUser = 'dev'
$DevLoginPass = 'dev-password'

# Write text files as UTF-8 WITHOUT a BOM and with \n line ends, exactly like
# the bash script. (Windows PowerShell's Set-Content -Encoding UTF8 adds a BOM.)
function Write-PlainFile([string]$Path, [string[]]$Lines) {
    $text = ($Lines -join "`n") + "`n"
    [IO.File]::WriteAllText($Path, $text, (New-Object Text.UTF8Encoding($false)))
}

# Random letters+digits, used for the DB password and the automation secret.
function New-RandomToken([int]$Length, [string]$Alphabet) {
    $bytes = New-Object byte[] $Length
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    -join ($bytes | ForEach-Object { $Alphabet[$_ % $Alphabet.Length] })
}

# -- 1. Tools and server ----------------------------------
if (-not (Get-Command php -ErrorAction SilentlyContinue)) {
    Write-Error 'php.exe not found. Install PHP for Windows and add its folder to PATH.'
}

# Find the database command-line client. MariaDB's is mariadb.exe; MySQL
# and XAMPP ship mysql.exe, which accepts the same options used here.
# Order: -DbClient, then PATH, then the usual install folders.
$Mariadb = $DbClient
if (-not $Mariadb) {
    $Mariadb = (Get-Command mariadb, mysql -ErrorAction SilentlyContinue |
                Select-Object -First 1).Source
}
if (-not $Mariadb) {
    $candidates = @(
        'C:\Program Files\MariaDB*\bin\mariadb.exe',
        'C:\Program Files\MariaDB*\bin\mysql.exe',
        'C:\Program Files\MySQL\MySQL Server*\bin\mysql.exe',
        'C:\xampp\mysql\bin\mysql.exe',
        'C:\laragon\bin\mysql\*\bin\mysql.exe'
    )
    $Mariadb = Get-ChildItem $candidates -ErrorAction SilentlyContinue |
               Sort-Object FullName -Descending | Select-Object -First 1 -ExpandProperty FullName
}
if (-not $Mariadb -or -not (Test-Path $Mariadb)) {
    Write-Error ('No mariadb.exe / mysql.exe found. Install MariaDB for Windows ' +
                 '(https://mariadb.org/download/), or pass its path: ' +
                 ".\dev\setup.ps1 -DbClient 'C:\path\to\mariadb.exe'")
}
Write-Host "Database client: $Mariadb"

# On Windows the MariaDB "root" account has the password you chose in the
# installer. It is asked once and handed to mariadb.exe through MYSQL_PWD,
# an environment variable that lives only inside this PowerShell process.
$secure = Read-Host 'MariaDB root password (the one chosen in the installer)' -AsSecureString
$env:MYSQL_PWD = [Runtime.InteropServices.Marshal]::PtrToStringAuto(
    [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))

function Invoke-AdminSql([string]$Sql, [string]$Database = '') {
    $mdbArgs = @('-u', 'root', '-h', 'localhost', '--default-character-set=utf8mb4', '-N', '-e', $Sql)
    if ($Database) { $mdbArgs += $Database }
    $out = & $Mariadb @mdbArgs
    if ($LASTEXITCODE -ne 0) { throw "mariadb failed on: $Sql" }
    $out
}

New-Item -ItemType Directory -Force -Path (Join-Path $Root 'reservations\app') | Out-Null

# Everything that uses the root password sits inside try { } finally { }:
# the finally block runs even when a step fails, so MYSQL_PWD never stays
# behind in your PowerShell window.
try {
    try {
        Invoke-AdminSql 'SELECT 1' | Out-Null
    } catch {
        throw 'Cannot reach MariaDB as root. Is the "MariaDB" service running (services.msc) and the password right?'
    }

    # -- 2. Database and restricted user ------------------
    if ($Reset) {
        Write-Host "Dropping database $DbName ..."
        Invoke-AdminSql "DROP DATABASE IF EXISTS ``$DbName``;" | Out-Null
    }

    # Keep the same password across runs: reuse it from db.env if present.
    $DbEnv = Join-Path $Root 'db.env'
    if (Test-Path $DbEnv) {
        $DbPass = ((Get-Content $DbEnv | Where-Object { $_ -like 'DB_PASS=*' }) -replace '^DB_PASS=', '').Trim()
    } else {
        $DbPass = New-RandomToken 24 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'
    }

    # Backticks inside a PowerShell "..." string are escapes, so `` gives one `.
    # On Windows, PHP reaches MariaDB over TCP (127.0.0.1 or ::1) rather than
    # a local socket, so the same user is created for all three addresses.
    $sql = "CREATE DATABASE IF NOT EXISTS ``$DbName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
    foreach ($h in @('localhost', '127.0.0.1', '::1')) {
        $sql += "CREATE USER IF NOT EXISTS '$DbUser'@'$h' IDENTIFIED BY '$DbPass'; " +
                "ALTER USER '$DbUser'@'$h' IDENTIFIED BY '$DbPass'; " +
                "GRANT ALL PRIVILEGES ON ``$DbName``.* TO '$DbUser'@'$h'; "
    }
    Invoke-AdminSql ($sql + 'FLUSH PRIVILEGES;') | Out-Null

    # db.env uses the same KEY=value format that app/includes/db.php parses.
    Write-PlainFile $DbEnv @(
        '# DEV database, generated by dev/setup.ps1. Not production.',
        'DB_HOST=localhost',
        "DB_NAME=$DbName",
        "DB_USER=$DbUser",
        "DB_PASS=$DbPass"
    )

    # -- 3. Schema (only when the tables do not exist yet) -
    # `source` makes mariadb.exe read the file itself: no PowerShell piping,
    # which would re-encode the text. mariadb wants forward slashes.
    $hasTables = Invoke-AdminSql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DbName' AND table_name='prenotazioni';"
    if ("$hasTables".Trim() -eq '0') {
        Write-Host 'Loading schema ...'
        $schema = (Join-Path $Repo 'schema.sql') -replace '\\', '/'
        Invoke-AdminSql "source $schema" $DbName | Out-Null
    }

    # -- 4. Fake data (only when the tables are empty) ----
    $hasRows = Invoke-AdminSql "SELECT COUNT(*) FROM ``$DbName``.prenotazioni;"
    if ("$hasRows".Trim() -eq '0' -or $Reset) {
        Write-Host 'Seeding fake data ...'
        & php (Join-Path $Repo 'dev\seed.php') $DbEnv
        if ($LASTEXITCODE -ne 0) { throw 'dev\seed.php failed' }
    }

    # -- 4b. Pitches 45-49: permanent freezes (see dev/own_pitches.php) --
    # PHP code in single quotes so PowerShell does not touch $argv.
    & php -r 'require $argv[1] . ''/dev/own_pitches.php''; devEnsureOwnPitchFreezes($argv[2] . ''/gestionale_data'');' $Repo $Root
    if ($LASTEXITCODE -ne 0) { throw 'own_pitches step failed' }

    # -- 5. Login credentials and config2.json copy -------
    if (-not (Test-Path (Join-Path $Root 'gestionale.env'))) {
        & php (Join-Path $Repo 'dev\make_login_env.php') $Root $DevLoginUser $DevLoginPass
        if ($LASTEXITCODE -ne 0) { throw 'dev\make_login_env.php failed' }
    }
    $config = Join-Path $Root 'reservations\app\config2.json'
    if (-not (Test-Path $config)) {
        Copy-Item (Join-Path $Repo 'dev\config2.sample.json') $config
    }

    # -- 6. automation.env (secret + switches for main/api/auto_assign.php) --
    $autoEnv = Join-Path $Root 'automation.env'
    if (-not (Test-Path $autoEnv)) {
        $secret = New-RandomToken 64 '0123456789abcdef'
        Write-PlainFile $autoEnv @(
            '# DEV settings for the Apps Script endpoint, generated by dev/setup.ps1. Not production.',
            "AUTOASSIGN_SECRET=$secret",
            'AUTOASSIGN_ENABLED=1',
            'AUTOASSIGN_DRY_RUN=0',
            'AUTOASSIGN_WRITE_CONFIG=1'
        )
    }

    # -- 7. Optional: billing test guests -----------------
    if ($BillingTest) {
        Write-Host 'Loading billing test cases ...'
        $sql = (Join-Path $Repo 'dev\billing_dryrun.sql') -replace '\\', '/'
        & $Mariadb -u root -h localhost --default-character-set=utf8mb4 -t -e "source $sql" $DbName
        if ($LASTEXITCODE -ne 0) { throw 'dev\billing_dryrun.sql failed' }
    }
}
finally {
    # Forget the root password as soon as the work is done.
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
}

Write-Host ''
Write-Host 'Dev environment ready.'
Write-Host "  Dev root : $Root"
Write-Host "  Database : $DbName (user $DbUser, localhost only)"
Write-Host "  Login    : $DevLoginUser / $DevLoginPass"
Write-Host '  Start app: .\dev\run.ps1'
