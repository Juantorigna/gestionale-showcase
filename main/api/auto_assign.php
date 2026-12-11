<?php
declare(strict_types=1);

// ============================================================
//  auto_assign.php — The address the Apps Script timer calls every 15 minutes
//  Location : main/api/auto_assign.php   (PUBLIC: reachable from the internet)
//
//  This file is deliberately thin. It collects the request, asks app/includes/automation.php whether
//  it may proceed, runs the engine, and turns the outcome into an HTTP status. All rules live in
//  app/includes/ (which IIS refuses to serve), so a bug here cannot expose logic or data.
//
//  It does NOT load bootstrap.php: bootstrap requires a logged-in browser session, and the timer has
//  none. Authentication here is the HMAC signature instead (see the header of automation.php), the
//  same reason login.php and move_to_usciti.php have their own flow.
//
//  Answers (body is always JSON; failures carry no details, they go to the server log and to
//  the table auto_assign_log):
//    200 {"ok":true,...}  run finished (also: {"ok":true,"status":"busy"} when another run holds the lock)
//    400 malformed body        401 bad signature or old timestamp    403 not HTTPS     405 not POST
//    409 nonce already used    413 body too large                    429 too soon after the last run
//    503 switched off (AUTOASSIGN_ENABLED)                           500 anything that went wrong inside
// ============================================================

ini_set('display_errors', '0');           // errors go to the server log, never into the response
date_default_timezone_set('Europe/Rome'); // the database stores local wall-clock times

// S13: headers for a JSON-only endpoint. Nothing here may be cached, sniffed, framed or scripted.
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Same root rule as bootstrap.php (this file is two levels below app-folder/, like main/php/).
define('GESTIONALE_ROOT', getenv('GESTIONALE_ROOT') ?: dirname(__DIR__, 4));

require dirname(__DIR__, 2) . '/app/includes/automation.php';

/** Send the answer and stop. Failures use the same shape on purpose: {"ok":false} and nothing else (S12). */
function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

/** Details for the manager, in the server's error log. Never in the response. */
function note(string $message): void
{
    error_log('[auto_assign] ' . $message . ' (from ' . ($_SERVER['REMOTE_ADDR'] ?? '?') . ')');
}

// ── 1. What arrived ───────────────────────────────────────
// Read at most one byte more than the limit: enough to notice "too big" without loading a huge body.
$raw = file_get_contents('php://input', false, null, 0, AUTOMATION_MAX_BODY + 1);
$raw = $raw === false ? '' : $raw;

// IIS sets HTTPS to "on" or "off". GESTIONALE_DEV_ALLOW_HTTP exists only so dev/run.sh (plain http on
// localhost) can be tested; in production the variable is not set, so HTTPS is required.
$https = (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off')
      || getenv('GESTIONALE_DEV_ALLOW_HTTP') === '1';

try {
    $settings = automationLoadSettings(GESTIONALE_ROOT . DIRECTORY_SEPARATOR . 'automation.env');
} catch (AutomationException $e) {
    note('settings: ' . $e->getMessage());
    respond(500, ['ok' => false]);
}

// ── 2. Checks that need no database ───────────────────────
$gate = automationGate([
    'https'     => $https,
    'method'    => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
    'raw'       => $raw,
    'signature' => (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? ''),
], $settings, time());

if ($gate['status'] !== 200) {
    note('refused ' . $gate['status'] . ': ' . $gate['reason']);
    if ($gate['status'] === 405) {
        header('Allow: POST');
    }
    respond($gate['status'], ['ok' => false]);
}

// ── 3. Database steps ─────────────────────────────────────
// A run may take a few seconds. If the timer's connection drops halfway, finish anyway: the pitch
// transaction is atomic, and stopping between "pitches saved" and "config2.json saved" would leave the
// public form out of date until the next run.
ignore_user_abort(true);
set_time_limit(120);

require dirname(__DIR__, 2) . '/app/includes/db.php';   // defines $pdo (exits with HTTP 500 if it cannot connect)

$now = new DateTimeImmutable('now');

try {
    automationEnsureTables($pdo);

    if (!automationClaimNonce($pdo, $gate['body']['nonce'], $now)) {                    // S6
        note('refused 409: nonce already used');
        respond(409, ['ok' => false]);
    }
    if (automationRecentRun($pdo, $now)) {                                              // S14
        note('refused 429: previous run started less than ' . AUTOMATION_MIN_INTERVAL . ' s ago');
        respond(429, ['ok' => false]);
    }

    // The run itself, with its audit row, lives in automation.php: the map page's "Alloca piazzole" button uses the same function.
    $result = automationExecuteRun($pdo, $now, $settings);
} catch (Throwable $e) {
    // PitchFreezeException (broken pitch_freezes.json, fail closed), database errors, anything unforeseen.
    // automationExecuteRun() has already closed the audit row as 'error'.
    note('run failed: ' . get_class($e) . ': ' . $e->getMessage());
    respond(500, ['ok' => false]);
}

// ── 4. Report ─────────────────────────────────────────────
$status  = $result['status'];
$summary = $result['summary'];
$dryRun  = $result['dryRun'];

if ($status === 'busy') {
    respond(200, ['ok' => true, 'status' => 'busy']);   // not an error: the other run is doing the work
}
if ($status !== 'ok') {
    note("run ended with status {$status}");
    respond(500, ['ok' => false]);
}

respond(200, ['ok' => true, 'status' => 'ok', 'dryRun' => $dryRun] + automationResponseFields($summary));
