<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';
require dirname(__DIR__, 2) . '/app/includes/db.php';

// ============================================================
//  download_usciti.php — CSV export of selected usciti columns
//                      + Stripe CSV filter (client-side)
//  Location : main/php/download_usciti.php
//  Version  : 4.1
//
//  Uses bootstrap.php + db.php (Group A page).
//  Parent includes provide:
//    • Security headers, CSP, session hardening
//    • Session validation (user_id + username)
//    • Inactivity timeout (1 hour), session rotation
//    • $_SESSION['csrf_token']
//    • $pdo (PDO, ERRMODE_EXCEPTION, no emulated prepares)
//    • GESTIONALE_ROOT constant
//    • h() HTML-escape helper
//
//  Exported columns (from `usciti`):
//    1. Nationality
//    2. Category
//    3. Prenotazione   ← "Yes" if Mail is non-empty, else "No"
//    4. Piazzola
//    5. Corrente
//    6. Amount         ← paid on Stripe (reconciled with the Stripe dashboard)
//    7. Arrival DateTime
//    8. Totale Addebito ← collected on site. Depends on the exit date:
//                         • up to 2026-03-29 (legacy): Total Charge is the full
//                           bill  →  Total Charge − Amount (only if Paid = 'Y')
//                         • from 2026-03-30: Total Charge is stored net of
//                           Amount and AmountAdvance  →  Total Charge +
//                           AmountAdvance (only if PaidInAdvance = 'Y')
//                         See NET_CHARGE_START below.
//    9. Entry Timestamp
//
//  Stripe card (client-side only):
//    Accepts any Stripe CSV export, filters by Captured=true
//    and Amount Refunded=0, outputs Date + Amount.
//    From 2026-09-23 (inclusive) 0.50 EUR is subtracted from each
//    amount (reservation fee covering Stripe costs). Logic lives in
//    ../js/download_usciti.js (FEE_START_DATE, RESERVATION_FEE).
//
//  Rate limit: 1 download per minute per IP (file-based).
// ============================================================

// ── Nationality normaliser ─────────────────────────────────
// Maps every known DB variant to a standardised English name.
// Input may be: Italian name, flag+ISO, ISO alone, adjective/
// demonym, English name (any case), or a compound like
// "Rented, Italy" / "OH-MR2005, Germany".

function normalizeNationality(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }

    // ── 1. Strip emoji flags (regional-indicator symbols) ──
    $clean = preg_replace('/[\x{1F1E0}-\x{1F1FF}]+/u', '', $raw);
    $clean = trim($clean);

    // ── 2. Lookup table  (keys are lowercase) ──────────────
    static $map = null;
    if ($map === null) {
        $map = [
            // --- Italy ---
            'italia'       => 'Italy',
            'it'           => 'Italy',
            'ita'          => 'Italy',
            'italy'        => 'Italy',
            'italiana'     => 'Italy',
            'italiano'     => 'Italy',
            'italien'      => 'Italy',

            // --- Germany ---
            'germania'     => 'Germany',
            'de'           => 'Germany',
            'germany'      => 'Germany',
            'tedesca'      => 'Germany',
            'tedesco'      => 'Germany',
            'deutsch'      => 'Germany',
            'deutsche'     => 'Germany',
            'deutschland'  => 'Germany',

            // --- France ---
            'francia'      => 'France',
            'fr'           => 'France',
            'france'       => 'France',
            'francese'     => 'France',
            'franese'      => 'France',   // typo in DB
            'français'     => 'France',
            'french'       => 'France',

            // --- Switzerland ---
            'svizzera'     => 'Switzerland',
            'ch'           => 'Switzerland',
            'switzerland'  => 'Switzerland',
            'swizterland'  => 'Switzerland', // typo in DB
            'schweiz'      => 'Switzerland',
            'suisse'       => 'Switzerland',

            // --- United Kingdom ---
            'regno unito'  => 'United Kingdom',
            'uk'           => 'United Kingdom',
            'gb'           => 'United Kingdom',
            'united kingdom' => 'United Kingdom',
            'gran bretagna'  => 'United Kingdom',
            'scozia'         => 'United Kingdom',

            // --- Spain ---
            'spagna'       => 'Spain',
            'es'           => 'Spain',
            'spain'        => 'Spain',
            'spagnola'     => 'Spain',
            'spagnolo'     => 'Spain',

            // --- Netherlands ---
            'paesi bassi'  => 'Netherlands',
            'nl'           => 'Netherlands',
            'netherlands'  => 'Netherlands',
            'olandese'     => 'Netherlands',
            'olanda'       => 'Netherlands',

            // --- Austria ---
            'austria'      => 'Austria',
            'at'           => 'Austria',
            'österreich'   => 'Austria',

            // --- Belgium ---
            'belgio'       => 'Belgium',
            'be'           => 'Belgium',
            'belgium'      => 'Belgium',

            // --- Sweden ---
            'svezia'       => 'Sweden',
            'se'           => 'Sweden',
            'sweden'       => 'Sweden',

            // --- Norway ---
            'norvegia'     => 'Norway',
            'no'           => 'Norway',
            'norway'       => 'Norway',

            // --- Denmark ---
            'danimarca'    => 'Denmark',
            'dk'           => 'Denmark',
            'denmark'      => 'Denmark',

            // --- Poland ---
            'polonia'      => 'Poland',
            'pl'           => 'Poland',
            'poland'       => 'Poland',

            // --- Czech Republic ---
            'repubblica ceca' => 'Czech Republic',
            'cz'              => 'Czech Republic',
            'czech republic'  => 'Czech Republic',

            // --- Finland ---
            'finlandia'    => 'Finland',
            'fi'           => 'Finland',
            'finland'      => 'Finland',

            // --- Portugal ---
            'portogallo'   => 'Portugal',
            'pt'           => 'Portugal',
            'portugal'     => 'Portugal',

            // --- Ireland ---
            'irlanda'      => 'Ireland',
            'ie'           => 'Ireland',
            'ireland'      => 'Ireland',

            // --- Romania ---
            'romania'      => 'Romania',
            'ro'           => 'Romania',

            // --- Slovenia ---
            'slovenia'     => 'Slovenia',
            'si'           => 'Slovenia',

            // --- Croatia ---
            'croazia'      => 'Croatia',
            'hr'           => 'Croatia',
            'croatia'      => 'Croatia',

            // --- Bulgaria ---
            'bulgaria'     => 'Bulgaria',
            'bg'           => 'Bulgaria',

            // --- Hungary ---
            'ungheria'     => 'Hungary',
            'hu'           => 'Hungary',
            'hungary'      => 'Hungary',

            // --- Greece ---
            'grecia'       => 'Greece',
            'gr'           => 'Greece',
            'greece'       => 'Greece',

            // --- Slovakia ---
            'slovacchia'   => 'Slovakia',
            'sk'           => 'Slovakia',
            'slovakia'     => 'Slovakia',

            // --- Malta ---
            'malta'        => 'Malta',
            'mt'           => 'Malta',

            // --- Estonia ---
            'estonia'      => 'Estonia',
            'ee'           => 'Estonia',

            // --- Latvia ---
            'lettonia'     => 'Latvia',
            'lv'           => 'Latvia',
            'latvia'       => 'Latvia',

            // --- Lithuania ---
            'lituania'     => 'Lithuania',
            'lt'           => 'Lithuania',
            'lithuania'    => 'Lithuania',

            // --- Luxembourg ---
            'luxembourg'   => 'Luxembourg',
            'lussemburgo'  => 'Luxembourg',
            'lu'           => 'Luxembourg',

            // --- Iceland ---
            'islanda'      => 'Iceland',
            'is'           => 'Iceland',
            'iceland'      => 'Iceland',

            // --- Argentina ---
            'argentina'    => 'Argentina',
            'ar'           => 'Argentina',

            // --- Brazil ---
            'brasile'      => 'Brazil',
            'brazil'       => 'Brazil',
            'br'           => 'Brazil',

            // --- Chile ---
            'cile'         => 'Chile',
            'cl'           => 'Chile',
            'chile'        => 'Chile',

            // --- Australia ---
            'australia'    => 'Australia',
            'au'           => 'Australia',

            // --- Georgia ---
            'georgia'      => 'Georgia',
            'ge'           => 'Georgia',

            // --- Moldova ---
            'moldavia'     => 'Moldova',
            'moldova'      => 'Moldova',
            'md'           => 'Moldova',

            // --- Turkey ---
            'turchia'      => 'Turkey',
            'tr'           => 'Turkey',
            'turkey'       => 'Turkey',

            // --- Taiwan ---
            'taiwan'       => 'Taiwan',
            'tw'           => 'Taiwan',

            // --- Israel ---
            'israele'      => 'Israel',
            'il'           => 'Israel',
            'israel'       => 'Israel',

            // --- United States ---
            'united states'  => 'United States',
            'united stated'  => 'United States',  // typo in DB
            'stati uniti'    => 'United States',
            'us'             => 'United States',
            'usa'            => 'United States',
        ];
    }

    // ── 3. Direct lookup ───────────────────────────────────
    $key = mb_strtolower($clean, 'UTF-8');
    if (isset($map[$key])) {
        return $map[$key];
    }

    // ── 4. Compound entries: "Rented, Italy", "OH-MR2005, Germany"
    //       Try to find a known country anywhere in the string.
    //       Longest-match-first so "United Kingdom" beats "UK".
    static $sortedNames = null;
    if ($sortedNames === null) {
        $sortedNames = array_keys($map);
        usort($sortedNames, function ($a, $b) {
            return mb_strlen($b) - mb_strlen($a);
        });
    }

    $keyLower = mb_strtolower($clean, 'UTF-8');
    foreach ($sortedNames as $candidate) {
        if (mb_strlen($candidate) >= 3 && mb_strpos($keyLower, $candidate) !== false) {
            return $map[$candidate];
        }
    }

    // ── 5. Fallback: return the original trimmed value ─────
    return $raw;
}

// ── Rate-limit constants ────────────────────────────────────
define('DL_RATE_FILE',     sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gestionale_dl_usciti.json');
define('DL_COOLDOWN_SECS', 60);

// ── Total Charge storage rule ───────────────────────────────
// Exits up to and including 2026-03-29 were saved by the old system:
// `Total Charge` is the FULL bill and Amount / AmountAdvance are parts of it.
// From 2026-03-30 `Total Charge` is stored net of both.
// Compared as a plain string with `Entry Timestamp` ('YYYY-MM-DD HH:MM:SS'
// sorts chronologically). Keep in sync with usciti_interfaccia.php.
define('NET_CHARGE_START', '2026-03-30 00:00:00');

/**
 * Load the rate-limit ledger from disk.
 *
 * @return array<string, int>  IP → last-download Unix timestamp
 */
function dl_load(): array
{
    if (!file_exists(DL_RATE_FILE)) {
        return [];
    }
    $data = json_decode((string)file_get_contents(DL_RATE_FILE), true);
    if (!is_array($data)) {
        return [];
    }

    // GDPR storage limitation: an IP address is personal data. An entry only matters
    // during the cooldown, so drop expired ones and save at once. (dl_record() used
    // to prune only when someone downloaded again, so the last IP stayed on disk.)
    $now  = time();
    $kept = array_filter($data, static fn($ts) => is_int($ts) && ($now - $ts) < DL_COOLDOWN_SECS);
    if (count($kept) !== count($data)) {
        dl_save($kept);
    }
    return $kept;
}

/**
 * Persist the rate-limit ledger.
 */
function dl_save(array $data): void
{
    file_put_contents(DL_RATE_FILE, json_encode($data), LOCK_EX);
}

/**
 * Check whether the given IP is still inside the cooldown window.
 */
function dl_is_throttled(string $ip): bool
{
    $data = dl_load();
    if (!isset($data[$ip])) {
        return false;
    }
    return (time() - $data[$ip]) < DL_COOLDOWN_SECS;
}

/**
 * Record a download timestamp for the given IP.
 * Also prunes entries older than 5 minutes to keep the file small.
 */
function dl_record(string $ip): void
{
    $data = dl_load();
    $now  = time();

    // Prune stale entries (older than 5 min)
    foreach ($data as $k => $ts) {
        if (($now - $ts) > 300) {
            unset($data[$k]);
        }
    }

    $data[$ip] = $now;
    dl_save($data);
}

/**
 * Return seconds remaining in cooldown (0 if not throttled).
 */
function dl_remaining(string $ip): int
{
    $data = dl_load();
    if (!isset($data[$ip])) {
        return 0;
    }
    $elapsed = time() - $data[$ip];
    return ($elapsed < DL_COOLDOWN_SECS) ? (DL_COOLDOWN_SECS - $elapsed) : 0;
}

// ── Resolve client IP ───────────────────────────────────────
$ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';

// ============================================================
//  POST handler — generate and stream CSV
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. CSRF — timing-safe comparison
    $submitted_csrf = (string)($_POST['csrf_token'] ?? '');

    if (
        $submitted_csrf === '' ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $submitted_csrf)
    ) {
        error_log('[download_usciti.php] CSRF token mismatch.');
        // Redirect back with error flag
        header('Location: download_usciti.php?error=csrf');
        exit();
    }

    // 2. Rate-limit check
    if (dl_is_throttled($ip)) {
        $remaining = dl_remaining($ip);
        header('Location: download_usciti.php?error=rate&wait=' . $remaining);
        exit();
    }

    // 3. Parse optional date-range filters
    $dateFrom = trim((string)($_POST['date_from'] ?? ''));
    $dateTo   = trim((string)($_POST['date_to']   ?? ''));

    // Validate format (YYYY-MM-DD) — discard anything else
    if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $dateFrom = '';
    }
    if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $dateTo = '';
    }

    // 4. Query — only the columns we need, with optional date filter
    try {
        $where  = [];
        $params = [];

        if ($dateFrom !== '') {
            $where[]            = '`Entry Timestamp` >= :date_from';
            $params[':date_from'] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '') {
            $where[]          = '`Entry Timestamp` <= :date_to';
            $params[':date_to'] = $dateTo . ' 23:59:59';
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT `Nationality`,
                    `Category`,
                    `Mail`,
                    `Piazzola`,
                    `Corrente`,
                    `Paid`,
                    `Amount`,
                    `AmountAdvance`,
                    `PaidInAdvance`,
                    `Arrival DateTime`,
                    `Total Charge`,
                    `Entry Timestamp`
             FROM   `usciti`
             {$whereSql}
             ORDER  BY `Entry Timestamp` ASC"
        );
        $stmt->execute($params);
    } catch (PDOException $e) {
        error_log('[download_usciti.php] Query failed: ' . $e->getMessage());
        header('Location: download_usciti.php?error=db');
        exit();
    }

    // 4. Record this download for rate limiting
    dl_record($ip);

    // 5. Stream CSV
    $filename = 'usciti_export_' . date('Ymd_His') . '.csv';

    // Override CSP for file download (no HTML rendered)
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    header('Pragma: no-cache');

    $out = fopen('php://output', 'w');

    if ($out === false) {
        error_log('[download_usciti.php] Failed to open php://output');
        http_response_code(500);
        exit();
    }

    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");

    // Header row
    fputcsv($out, [
        'Nazionalità',
        'Categoria',
        'Prenotazione',
        'Piazzola',
        'Corrente',
        'Importo',
        'Arrivo',
        'Totale Addebito',
        'Uscita',
    ], ';');

    // Data rows
    while ($row = $stmt->fetch()) {

        // Mail → "Yes" / "No"
        $mailRaw = trim((string)($row['Mail'] ?? ''));
        $prenotazione = ($mailRaw !== '') ? 'Yes' : 'No';

        // Dates in Italian format (date only, no time)
        $arrivo = '';
        if (!empty($row['Arrival DateTime'])) {
            $dt = new DateTime($row['Arrival DateTime']);
            $arrivo = $dt->format('d/m/Y');
        }

        $uscita = '';
        if (!empty($row['Entry Timestamp'])) {
            $dt = new DateTime($row['Entry Timestamp']);
            $uscita = $dt->format('d/m/Y');
        }

        // Amount
        $amount = is_numeric($row['Amount'] ?? null)
            ? number_format((float)$row['Amount'], 2, ',', '')
            : '';

        // Collected on site (Stripe is taken from its dashboard).
        // The rule depends on when the row was saved (see NET_CHARGE_START):
        //   legacy (exit <= 2026-03-29): Total Charge is the full bill, so the
        //     on-site part is Total Charge minus what was paid on Stripe. The
        //     advance is already inside Total Charge and is NOT added again.
        //   net (exit >= 2026-03-30): Total Charge is already net of Amount and
        //     AmountAdvance, so on-site = Total Charge + the advance paid on arrival.
        $tc  = is_numeric($row['Total Charge']  ?? null) ? (float)$row['Total Charge']  : 0.0;
        $adv = (($row['PaidInAdvance'] ?? '') === 'Y' && is_numeric($row['AmountAdvance'] ?? null))
            ? (float)$row['AmountAdvance']
            : 0.0;
        $stripe = (($row['Paid'] ?? '') === 'Y' && is_numeric($row['Amount'] ?? null))
            ? (float)$row['Amount']
            : 0.0;

        $totalSum = ((string)($row['Entry Timestamp'] ?? '') < NET_CHARGE_START)
            ? max(0.0, $tc - $stripe)
            : $tc + $adv;

        $totalCharge = ($totalSum > 0.0)
            ? number_format($totalSum, 2, ',', '')
            : '';

        fputcsv($out, [
            normalizeNationality((string)($row['Nationality'] ?? '')),
            (string)($row['Category']    ?? ''),
            $prenotazione,
            (string)($row['Piazzola']    ?? ''),
            (string)($row['Corrente']    ?? ''),
            $amount,
            $arrivo,
            $totalCharge,
            $uscita,
        ], ';');
    }

    fclose($out);
    exit();
}

// ============================================================
//  GET — render the download page
// ============================================================

// Build error message from query string (if redirected after POST failure)
$errorMsg = '';
$errorKey = (string)($_GET['error'] ?? '');

switch ($errorKey) {
    case 'csrf':
        $errorMsg = 'Richiesta non valida. Ricaricare la pagina e riprovare.';
        break;
    case 'rate':
        $wait = max(1, (int)($_GET['wait'] ?? DL_COOLDOWN_SECS));
        $errorMsg = "Troppi download. Riprovare tra {$wait} secondi.";
        break;
    case 'db':
        $errorMsg = 'Errore del database. Riprovare più tardi.';
        break;
}

$csrfSafe  = h($_SESSION['csrf_token']);
$errorSafe = ($errorMsg !== '') ? h($errorMsg) : '';

// Check current cooldown for the download button state
$cooldownRemaining = dl_remaining($ip);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Area Camper Demo — Download Usciti</title>
    <link rel="stylesheet" href="../css/download_usciti.css?v=4.2">
</head>
<body>
<div class="dashboard-container">

    <h1>Area Camper Demo &nbsp;|&nbsp; Download Usciti</h1>

    <!-- ── Download card (DB export) ──────────────────────── -->
    <div class="download-card">
        <h2>Esporta dati Usciti (CSV)</h2>

        <p class="download-description">
            Scarica un file CSV con le seguenti colonne:
            Nazionalità, Categoria, Prenotazione (Yes/No),
            Piazzola, Corrente, Importo, Arrivo,
            Totale Addebito, Uscita.
        </p>

        <?php if ($errorSafe !== ''): ?>
            <p class="error-msg" role="alert" aria-live="assertive">
                <?= $errorSafe ?>
            </p>
        <?php endif; ?>

        <form method="POST" action="download_usciti.php" id="downloadForm">
            <input type="hidden" name="csrf_token" value="<?= $csrfSafe ?>">

            <div class="date-range">
                <label class="date-label">
                    Da
                    <input type="date" name="date_from" id="dateFrom">
                </label>
                <label class="date-label">
                    A
                    <input type="date" name="date_to" id="dateTo">
                </label>
            </div>
            <p class="date-hint">Lascia vuoto per scaricare tutti i dati.</p>

            <button type="submit"
                    id="downloadBtn"
                    class="btn-download"
                    <?= ($cooldownRemaining > 0) ? 'disabled' : '' ?>
                    data-cooldown="<?= $cooldownRemaining ?>">
                Scarica CSV
            </button>
        </form>

        <p id="cooldownMsg" class="cooldown-msg js-hidden" aria-live="polite"></p>
    </div>

    <!-- ── Stripe filter card (client-side) ───────────────── -->
    <div class="download-card stripe-card">
        <h2>Filtra Export Stripe</h2>

        <p class="download-description">
            Carica un export CSV di Stripe (qualsiasi numero di colonne).
            Verranno estratti solo i pagamenti con
            <strong>Captured&nbsp;=&nbsp;true</strong> e
            <strong>Amount&nbsp;Refunded&nbsp;=&nbsp;0</strong>.
            Il risultato conterrà due colonne: Data e Importo.
            Dal <strong>23/09/2026</strong> (incluso) da ogni importo
            vengono sottratti <strong>0,50&nbsp;&euro;</strong>
            (costo di prenotazione a copertura delle commissioni Stripe).
        </p>

        <p id="stripeError" class="error-msg js-hidden" role="alert" aria-live="assertive"></p>

        <div class="stripe-upload-area" id="stripeDropZone">
            <label class="file-label" for="stripeFileInput">
                <span class="file-label-icon">&#128206;</span>
                <span class="file-label-text">Scegli file CSV o trascinalo qui</span>
            </label>
            <input type="file"
                   id="stripeFileInput"
                   accept=".csv,text/csv"
                   class="file-input-hidden">
        </div>

        <p id="stripeFileName" class="file-name-display js-hidden"></p>

        <div id="stripeStats" class="stripe-stats js-hidden" aria-live="polite">
            <span id="statTotal"></span>
            <span id="statKept"></span>
            <span id="statSkipped"></span>
        </div>

        <button type="button"
                id="stripeDownloadBtn"
                class="btn-download btn-stripe"
                disabled>
            Scarica CSV Filtrato
        </button>
    </div>

</div>

<script src="../js/download_usciti.js?v=4.4" defer></script>
</body>
</html>
