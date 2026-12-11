<?php
declare(strict_types=1);

// ============================================================
//  automation.php — Everything the Apps Script timer needs, except the engine itself
//  Location : app/includes/automation.php
//
//  The picture (the whole chain, left to right):
//
//    Apps Script timer ──HTTPS POST──▶ main/api/auto_assign.php ──▶ this file ──▶ engineRun()
//    (every 15 minutes)                (public, thin)               (checks)       (pitch_engine.php)
//
//  The URL of the endpoint is public: anyone who finds it can send it a request. This file is
//  what makes sure that only YOUR Apps Script can make it do anything. Three ideas carry the design:
//
//    1. SIGNATURE (HMAC-SHA256). Both sides know a secret. The sender computes
//       hmac(secret, body) and sends it in a header; the server computes the same and compares.
//       The secret itself never travels, and changing one byte of the body breaks the signature.
//    2. FRESHNESS. The body holds a timestamp and a one-time id (nonce). A request older than
//       5 minutes is refused, and a nonce is accepted once only, so a copy of a valid request
//       captured on the wire cannot be sent again ("replay").
//    3. NOTHING FROM OUTSIDE DECIDES ANYTHING. The engine ignores the body apart from those two
//       fields: no date, id or SQL fragment arrives from the network.
//
//  The order of the checks matters: the cheap ones that need no database come first (automationGate),
//  so an anonymous request costs almost nothing and reaches no logic. The database steps (nonce, rate
//  limit, audit log) come only after the signature is proven.
//
//  Secrets and switches live in GESTIONALE_ROOT/automation.env (next to db.env, outside the web root,
//  never in git). See automationLoadSettings().
//
//  Plan and security checklist (S1-S15): docs/roadmap_auto_piazzola.md, Phase 3.
// ============================================================

require_once __DIR__ . '/pitch_engine.php';

class AutomationException extends RuntimeException
{
}

/** S3: the real body is ~100 bytes ({"ts":...,"nonce":"..."}). Anything bigger is abuse. */
const AUTOMATION_MAX_BODY = 1024;

/** S5: a signed request is valid for this many seconds either side of the server clock. */
const AUTOMATION_TS_WINDOW = 300;

/** S14: two accepted runs closer than this are refused (HTTP 429). The timer runs every 900 s. */
const AUTOMATION_MIN_INTERVAL = 60;

/** Nonces are kept this long (they only need to outlive AUTOMATION_TS_WINDOW; a day is generous and cheap). */
const AUTOMATION_NONCE_KEEP = '-1 day';

/** Audit rows older than this are deleted at each run (96 rows a day, so ~9,000 rows kept). */
const AUTOMATION_LOG_KEEP = '-90 days';

/** At most this many pitch changes are written into one audit row (a run normally has a handful). */
const AUTOMATION_LOG_MAX_CHANGES = 100;

const AUTOMATION_NONCE_DDL = "CREATE TABLE IF NOT EXISTS `auto_assign_nonce` (
  `nonce`      VARCHAR(64) NOT NULL,
  `created_at` DATETIME    NOT NULL,
  PRIMARY KEY (`nonce`),
  KEY `idx_created` (`created_at`)
)";

const AUTOMATION_LOG_DDL = "CREATE TABLE IF NOT EXISTS `auto_assign_log` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`  DATETIME     NOT NULL,
  `finished_at` DATETIME     DEFAULT NULL,
  `status`      VARCHAR(20)  NOT NULL,
  `dry_run`     TINYINT(1)   NOT NULL DEFAULT 0,
  `summary`     MEDIUMTEXT   DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_started` (`started_at`)
)";

// ── Settings (automation.env) ─────────────────────────────

/**
 * Parse the text of a KEY=value file. Same format and rules as db.env (see db.php): one pair per line,
 * '#' starts a comment, whitespace around key and value is dropped.
 *
 * @return array<string, string>
 */
function automationParseEnv(string $contents): array
{
    $env = [];
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value]       = explode('=', $line, 2);
        $env[trim($key)] = trim($value);
    }

    return $env;
}

/**
 * Read automation.env and turn it into settings.
 *
 * Keys:
 *   AUTOASSIGN_SECRET        64 hex characters (S7, S8). Create one with:  php -r "echo bin2hex(random_bytes(32));"
 *   AUTOASSIGN_ENABLED       "1" = the endpoint works. Anything else, or missing = it answers 503 (S10 kill switch).
 *   AUTOASSIGN_DRY_RUN       "0" = save pitches and config2.json. Anything else, or missing = DRY RUN: the whole run happens
 *                            and is logged, but nothing is saved. A missing line must never mean "write".
 *   AUTOASSIGN_WRITE_CONFIG  "0" = save the pitches but leave config2.json alone (a rollout step). Default "1".
 *
 * @return array{secret: string, enabled: bool, dryRun: bool, writeConfig: bool}
 * @throws AutomationException when the file is missing or the secret is not acceptable.
 */
function automationLoadSettings(string $path): array
{
    $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
    if ($contents === false) {
        throw new AutomationException("automation.env not readable: {$path}");
    }
    $env = automationParseEnv($contents);

    $secret = $env['AUTOASSIGN_SECRET'] ?? '';
    if (preg_match('/^[0-9a-f]{64}$/i', $secret) !== 1) {
        throw new AutomationException('AUTOASSIGN_SECRET must be exactly 64 hex characters');
    }

    return [
        'secret'      => $secret,
        'enabled'     => ($env['AUTOASSIGN_ENABLED'] ?? '') === '1',
        'dryRun'      => ($env['AUTOASSIGN_DRY_RUN'] ?? '1') !== '0',
        'writeConfig' => ($env['AUTOASSIGN_WRITE_CONFIG'] ?? '1') !== '0',
    ];
}

// ── Request checks that need no database ──────────────────

/**
 * The signature a sender must put in the X-Signature header: HMAC-SHA256 of the raw body, key = the secret,
 * written as 64 lowercase hex characters. This is the standard HMAC (RFC 2104), so Apps Script's
 * Utilities.computeHmacSha256Signature produces the same bytes.
 */
function automationSign(string $rawBody, string $secret): string
{
    return hash_hmac('sha256', $rawBody, $secret);
}

/**
 * Is the signature right? hash_equals() compares in constant time. A plain "===" stops at the first
 * different character, so the time it takes would tell an attacker, character by character, how much of
 * a guessed signature was correct.
 */
function automationSignatureValid(string $rawBody, string $signature, string $secret): bool
{
    $signature = strtolower(trim($signature));

    return $signature !== '' && hash_equals(automationSign($rawBody, $secret), $signature);
}

/**
 * Read the body of a request whose signature is already proven.
 * Accepts only {"ts": <integer>, "nonce": "<16-64 letters, digits or dashes>"}; extra fields are ignored (S9).
 *
 * @return array{ts: int, nonce: string}|null null = not a body we sent.
 */
function automationParseBody(string $rawBody): ?array
{
    try {
        $data = json_decode($rawBody, true, 4, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($data) || !is_int($data['ts'] ?? null) || !is_string($data['nonce'] ?? null)
        || preg_match('/^[A-Za-z0-9-]{16,64}$/', $data['nonce']) !== 1) {
        return null;
    }

    return ['ts' => $data['ts'], 'nonce' => $data['nonce']];
}

/** S5: is the timestamp within the window of the server clock? (Both directions: a clock ahead is also refused.) */
function automationTimestampFresh(int $ts, int $now, int $window = AUTOMATION_TS_WINDOW): bool
{
    return abs($now - $ts) <= $window;
}

/**
 * Every check that needs no database, in the order that keeps unauthenticated requests cheap.
 * The endpoint turns the answer into an HTTP response; nothing here touches HTTP, so each rule is tested
 * on its own (tests/automation_test.php).
 *
 * @param array{https: bool, method: string, raw: string, signature: string} $request
 * @param array{secret: string, enabled: bool} $settings
 *
 * @return array{status: int, reason: string, body: ?array{ts: int, nonce: string}}
 *         status 200 = go on to the database steps. Otherwise the HTTP code to answer, and a reason for the server log only.
 */
function automationGate(array $request, array $settings, int $now): array
{
    $reject = static fn (int $status, string $reason): array => ['status' => $status, 'reason' => $reason, 'body' => null];

    if (!$request['https']) {                                                            // S1
        return $reject(403, 'not https');
    }
    if ($request['method'] !== 'POST') {                                                 // S2
        return $reject(405, 'method ' . $request['method']);
    }
    if (strlen($request['raw']) > AUTOMATION_MAX_BODY) {                                 // S3
        return $reject(413, 'body too large');
    }
    if (!automationSignatureValid($request['raw'], $request['signature'], $settings['secret'])) {   // S4
        return $reject(401, 'bad or missing signature');
    }
    // From here on the sender is proven to know the secret.
    $body = automationParseBody($request['raw']);
    if ($body === null) {
        return $reject(400, 'malformed body');
    }
    if (!automationTimestampFresh($body['ts'], $now)) {                                  // S5
        return $reject(401, 'timestamp outside the window');
    }
    if (!$settings['enabled']) {                                                         // S10
        return $reject(503, 'disabled by AUTOASSIGN_ENABLED');
    }

    return ['status' => 200, 'reason' => '', 'body' => $body];
}

// ── Database steps (only after automationGate() said 200) ─

/** Create the two bookkeeping tables if they are missing (see engineEnsureTable() for why only if missing). */
function automationEnsureTables(PDO $pdo): void
{
    engineEnsureTable($pdo, 'auto_assign_nonce', AUTOMATION_NONCE_DDL);
    engineEnsureTable($pdo, 'auto_assign_log', AUTOMATION_LOG_DDL);
}

/**
 * S6: remember a nonce; refuse it the second time.
 *
 * The PRIMARY KEY on `nonce` does the work: inserting the same value twice makes MySQL raise a
 * "duplicate entry" error (SQLSTATE 23000). That is safer than "SELECT, then INSERT if absent", where two
 * simultaneous copies of one request could both pass the SELECT before either inserts.
 *
 * @return bool true = new nonce, go on. false = already used (replay).
 */
function automationClaimNonce(PDO $pdo, string $nonce, DateTimeImmutable $now): bool
{
    $pdo->prepare('DELETE FROM auto_assign_nonce WHERE created_at < :cutoff')
        ->execute(['cutoff' => $now->modify(AUTOMATION_NONCE_KEEP)->format('Y-m-d H:i:s')]);

    try {
        $pdo->prepare('INSERT INTO auto_assign_nonce (nonce, created_at) VALUES (:n, :t)')
            ->execute(['n' => $nonce, 't' => $now->format('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? '') === '23000') {
            return false;
        }
        throw $e;
    }

    return true;
}

/** S14: did an accepted run start less than $seconds ago? Reads the audit table. */
function automationRecentRun(PDO $pdo, DateTimeImmutable $now, int $seconds = AUTOMATION_MIN_INTERVAL): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM auto_assign_log WHERE started_at > :cutoff');
    $stmt->execute(['cutoff' => $now->modify("-{$seconds} seconds")->format('Y-m-d H:i:s')]);

    return (int) $stmt->fetchColumn() > 0;
}

/** S15: open an audit row ("started"). If PHP dies mid-run the row stays "started", which tells you a run crashed. */
function automationLogStart(PDO $pdo, DateTimeImmutable $now, bool $dryRun): int
{
    $pdo->prepare('DELETE FROM auto_assign_log WHERE started_at < :cutoff')
        ->execute(['cutoff' => $now->modify(AUTOMATION_LOG_KEEP)->format('Y-m-d H:i:s')]);
    $pdo->prepare("INSERT INTO auto_assign_log (started_at, status, dry_run) VALUES (:t, 'started', :d)")
        ->execute(['t' => $now->format('Y-m-d H:i:s'), 'd' => $dryRun ? 1 : 0]);

    return (int) $pdo->lastInsertId();
}

/** S15: close the audit row with the final status and the summary (JSON). */
function automationLogFinish(PDO $pdo, int $id, DateTimeImmutable $finished, string $status, array $summary): void
{
    $pdo->prepare('UPDATE auto_assign_log SET finished_at = :t, status = :s, summary = :j WHERE id = :id')
        ->execute(['t' => $finished->format('Y-m-d H:i:s'), 's' => $status, 'j' => json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $id]);
}

// ── One audited run ───────────────────────────────────────

/**
 * Run the engine once, with an audit row. This is the ONE place that knows how a run is performed, so the
 * Apps Script timer (main/api/auto_assign.php) and the manager's "Alloca piazzole" button on the map page
 * (app/actions/run_engine.php) can never drift apart: same settings, same dry-run rule, same audit table.
 *
 * Steps: open the audit row; for a dry run make the database session READ ONLY (so even a bug in the engine
 * could not write); run engineRun(); close the audit row with the final status and the summary.
 *
 * @param array{secret: string, enabled: bool, dryRun: bool, writeConfig: bool} $settings From automationLoadSettings().
 * @return array{status: string, dryRun: bool, summary: array}
 *         status: 'ok' | 'busy' (another run holds the lock, nothing done) | 'integrity' (checks failed, nothing saved)
 *                 | 'availability_error' (pitches saved, config2.json could not be updated)
 * @throws Throwable anything unforeseen (broken pitch_freezes.json, database error). The audit row is closed as
 *         'error' first, then the exception goes on to the caller, who decides how to report it.
 */
function automationExecuteRun(PDO $pdo, DateTimeImmutable $now, array $settings): array
{
    $dryRun = $settings['dryRun'];
    $logId  = automationLogStart($pdo, $now, $dryRun);

    try {
        // The audit row is written afterwards, once the session is read-write again.
        if ($dryRun) {
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        }
        try {
            $run = engineRun($pdo, $now, [
                'write'       => !$dryRun,
                'writeConfig' => $settings['writeConfig'],
                // markMoved stays false: rewriting a plate is a dev-only test aid and must never reach production.
            ]);
        } finally {
            if ($dryRun) {
                $pdo->exec('SET SESSION TRANSACTION READ WRITE');
            }
        }
    } catch (Throwable $e) {
        try {
            automationLogFinish($pdo, $logId, new DateTimeImmutable('now'), 'error', ['error' => get_class($e) . ': ' . $e->getMessage()]);
        } catch (Throwable) {
            // the audit row is best effort here; the caller logs the original error
        }
        throw $e;
    }

    $summary = automationSummarize($run);
    $status  = match (true) {
        $run['busy']                       => 'busy',
        $run['problems'] !== []            => 'integrity',
        $run['availabilityError'] !== null => 'availability_error',
        default                            => 'ok',
    };
    automationLogFinish($pdo, $logId, new DateTimeImmutable('now'), $status, $summary);

    return ['status' => $status, 'dryRun' => $dryRun, 'summary' => $summary];
}

// ── A run started by a change of data ─────────────────────

/**
 * Run the engines (pitch allocation + reservation blocking) right after staff saved a guest, so the map and the
 * public form follow the change at once instead of waiting for the next 15-minute timer run.
 *
 * Called by registra.php and edit.php AFTER their database write has succeeded. The guest is already saved by
 * then, so this function must never be able to undo or break that: it catches everything, logs the detail to the
 * server log and returns a one-word outcome. The caller ignores the outcome and redirects as usual; whatever this
 * run could not do, the next timer run does.
 *
 * It follows the same switches as the timer and the "Alloca piazzole" button (automation.env), through the same
 * automationExecuteRun(), so it leaves the same audit row in auto_assign_log:
 *   • AUTOASSIGN_ENABLED=0     the kill switch also stops this: no run;
 *   • AUTOASSIGN_DRY_RUN != 0  a trial run: logged, nothing saved.
 * If another run holds the engine lock (the timer is working right now) this one steps aside ('busy'): that run
 * started before this save, so the change is picked up by the next one.
 *
 * @param string $source Who asks, for the server log only (e.g. 'registra.php').
 * @return string 'ok' | 'dry' (trial run, nothing saved) | 'busy' | 'disabled' | 'no-settings' | 'failed'
 */
function automationRunAfterChange(PDO $pdo, string $envPath, string $source): string
{
    try {
        $settings = automationLoadSettings($envPath);
    } catch (AutomationException $e) {
        error_log("[{$source}] engines not run, settings: " . $e->getMessage());
        return 'no-settings';
    }
    if (!$settings['enabled']) {
        return 'disabled';
    }

    // The session is not needed any more (the caller only redirects). Release its lock so the manager's other tabs
    // are not frozen while the run lasts. ignore_user_abort: if the browser gives up, finish anyway, because
    // stopping between "pitches saved" and "config2.json saved" would leave the public form out of date.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    ignore_user_abort(true);
    set_time_limit(120);

    try {
        automationEnsureTables($pdo);
        $result = automationExecuteRun($pdo, new DateTimeImmutable('now'), $settings);
    } catch (Throwable $e) {
        error_log("[{$source}] engines failed: " . get_class($e) . ': ' . $e->getMessage());
        return 'failed';
    }

    if ($result['status'] === 'ok') {
        return $result['dryRun'] ? 'dry' : 'ok';
    }
    // busy, integrity, availability_error: the audit row has the detail; keep a line in the server log too.
    error_log("[{$source}] engines run ended as '{$result['status']}'");

    return $result['status'] === 'busy' ? 'busy' : 'failed';
}

// ── Reporting ─────────────────────────────────────────────

/**
 * Condense what engineRun() returned into numbers (and, for the audit table only, the list of changed pitches).
 *
 * The same array is stored in auto_assign_log.summary. The caller of the endpoint gets only the counts
 * (automationResponseFields), because the pitch list is none of the caller's business (S12).
 */
function automationSummarize(array $run): array
{
    $summary = [];
    if ($run['loaded'] !== null) {
        $assigned = $unassigned = 0;
        $changes  = [];
        foreach ($run['loaded']['movable'] as $r) {
            $decision = $run['decisions'][$r['id']] ?? ['pitch' => null, 'reason' => ''];
            $decision['pitch'] === null ? $unassigned++ : $assigned++;
            if ($decision['pitch'] !== $r['current'] && count($changes) < AUTOMATION_LOG_MAX_CHANGES) {
                $changes[] = ['id' => $r['id'], 'from' => $r['current'], 'to' => $decision['pitch'], 'why' => substr((string) $decision['reason'], 0, 200)];
            }
        }
        $summary += [
            'fixed'      => count($run['loaded']['fixed']),
            'movable'    => count($run['loaded']['movable']),
            'assigned'   => $assigned,
            'unassigned' => $unassigned,
            'skipped'    => count($run['loaded']['skipped']),
            'warnings'   => count($run['loaded']['warnings']),
            'streetInversions' => (int) ($run['streetInversions'] ?? 0),
            'changes'    => $changes,
        ];
    }
    if ($run['saved'] !== null) {
        $summary['saved'] = $run['saved'];
    }
    if ($run['problems'] !== []) {
        $summary['problems'] = array_slice($run['problems'], 0, 20);
    }
    if ($run['availability'] !== null) {
        $auto = $run['availability']['auto'];
        $summary['blockedDates']    = count($auto['arrivalDisabledDates']);
        $summary['lengthEntries']   = count($auto['lengthRestrictions']);
        $summary['arrivalHoursDays'] = count($auto['arrivalTimeRestrictions'] ?? []);
        $summary['departureLimits']  = count($auto['departureLimits'] ?? []);
        $summary['configChanged']   = $run['availability']['changed'];
        $summary['configWritten']   = $run['availability']['written'];

        // The blocks themselves, so that a DRY RUN shows WHICH dates, lengths and hours the public form would lose.
        // Only what the engine computes: dates and lengths the manager already blocks by hand are not repeated here (the
        // engine does not write them either). Kept as flat lists so a database query can read them (README, "Production trigger").
        $periods = [];
        foreach ($auto['lengthRestrictions'] as $rule) {
            // A timed rule (startTime/endTime) blocks only part of the day: kept apart from the whole-day blocks of the same dates.
            $window = isset($rule['startTime']) ? $rule['startTime'] . '-' . $rule['endTime'] : '';
            $periods[$rule['startDate'] . '|' . $rule['endDate'] . '|' . $window][] = $rule['length'];
        }
        $lengths = [];
        foreach ($periods as $period => $list) {
            [$from, $to, $window] = explode('|', $period);
            $lengths[] = ['from' => $from, 'to' => $to, 'lengths' => implode(' ', $list)] + ($window === '' ? [] : ['hours' => $window]);
        }
        $hours = [];
        foreach ($auto['arrivalTimeRestrictions'] ?? [] as $date => $ranges) {
            foreach ($ranges as $range) {
                $hours[] = ['date' => $date, 'start' => $range['start'], 'end' => $range['end']];
            }
        }
        // The manager's own arrival ranges the engine would REPLACE (guests extended their stay, so the space comes later than the manager
        // allowed): date, the manager's range, the stricter range that takes its place. A live run deletes the manager's range for that date.
        $range = static fn (array $list): string => implode(', ', array_map(static fn (array $r): string => "{$r['start']}-{$r['end']}", $list));
        $moved = [];
        foreach ($run['availability']['movedForward'] ?? [] as $date => $move) {
            $moved[] = ['date' => $date, 'was' => $range($move['from']), 'becomes' => $range($move['to'])];
        }
        // Until what time a stay of a length may leave on a date (flat list, one row per date and length, like the others).
        $departures = [];
        foreach ($auto['departureLimits'] ?? [] as $limit) {
            $departures[] = ['date' => $limit['date'], 'length' => $limit['length'], 'latest' => $limit['latest']];
        }
        $summary['blocks'] = ['dates' => array_values($auto['arrivalDisabledDates']), 'lengths' => $lengths, 'hours' => $hours, 'movedForward' => $moved]
            + ($departures === [] ? [] : ['departures' => $departures]);   // the key appears only when there are limits
    }
    if ($run['availabilityError'] !== null) {
        $summary['availabilityError'] = $run['availabilityError'];
    }

    return $summary;
}

/** The counts the caller of the endpoint may see: no pitch numbers, no names, no file paths. */
function automationResponseFields(array $summary): array
{
    return array_intersect_key($summary, array_flip(['movable', 'assigned', 'unassigned', 'blockedDates', 'lengthEntries', 'arrivalHoursDays', 'configWritten']))
        + ['changed' => count($summary['changes'] ?? [])];
}
