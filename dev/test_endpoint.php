<?php
declare(strict_types=1);

// ============================================================
//  test_endpoint.php — Live test of main/api/auto_assign.php against the DEV database (DEV only)
//  Location : dev/test_endpoint.php
//  Usage    : dev/setup.sh            (once: creates the dev database and dev/.root/automation.env)
//             php dev/test_endpoint.php [port]
//
//  What it does:
//    1. starts a throw-away PHP web server on 127.0.0.1 (default port 8099) serving main/;
//    2. sends real, signed HTTP requests to the endpoint, exactly like the Apps Script timer will,
//       plus every kind of bad request (the checks of docs/roadmap_auto_piazzola.md, Phase 6.3);
//    3. checks the status code of each, and for the runs that matter also the database;
//    4. stops the server and puts automation.env back as it was.
//
//  It changes the DEV database (it blanks a few pitches, then lets the endpoint fill them again) and
//  refuses to start unless db.env points at localhost and a name ending _dev, like dev/seed.php.
//
//  Why a separate script from tests/automation_test.php: that one tests the decision rules in memory;
//  this one proves the pieces work together over HTTP: IIS-free PHP, the database tables, the lock,
//  the dry-run switch and the audit log.
// ============================================================

$repo = dirname(__DIR__);
$root = getenv('GESTIONALE_ROOT') ?: $repo . '/dev/.root';
$port = (int) ($argv[1] ?? 8099);
$url  = "http://127.0.0.1:{$port}/api/auto_assign.php";

// ── Safety: dev database only ─────────────────────────────
$dbEnv = [];
foreach (file($root . '/db.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $dbEnv[trim($k)] = trim($v);
    }
}
if (!in_array($dbEnv['DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true) || !str_ends_with($dbEnv['DB_NAME'] ?? '', '_dev')) {
    fwrite(STDERR, "Refusing: this script changes data and runs only against a local database whose name ends with _dev.\n");
    exit(3);
}
$envFile = $root . '/automation.env';
if (!is_file($envFile)) {
    fwrite(STDERR, "Missing {$envFile}. Run dev/setup.sh first.\n");
    exit(1);
}

$pdo = new PDO("mysql:host={$dbEnv['DB_HOST']};dbname={$dbEnv['DB_NAME']};charset=utf8mb4", $dbEnv['DB_USER'], $dbEnv['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

// ── automation.env: read the secret, and be able to switch settings and put them back ──
$originalEnv = file_get_contents($envFile);
preg_match('/^AUTOASSIGN_SECRET=([0-9a-f]{64})$/mi', $originalEnv, $m);
$secret = $m[1] ?? '';
if ($secret === '') {
    fwrite(STDERR, "No valid AUTOASSIGN_SECRET in {$envFile}.\n");
    exit(1);
}
$restore = static function () use ($envFile, $originalEnv, $root): void {
    file_put_contents($envFile, $originalEnv);
};
register_shutdown_function($restore);

/** Rewrite the switches in automation.env (the endpoint reads the file on every request). */
function setSwitches(string $envFile, string $original, array $values): void
{
    $text = $original;
    foreach ($values as $key => $value) {
        $text = preg_replace("/^{$key}=.*$/m", "{$key}={$value}", $text, -1, $count);
        if ($count === 0) {
            $text .= "\n{$key}={$value}";
        }
    }
    file_put_contents($envFile, $text);
}

// ── Throw-away web server ─────────────────────────────────
$server = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', $repo . '/main', $repo . '/dev/router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    $repo,
    array_merge(getenv(), [
        'GESTIONALE_ROOT'           => $root,
        'GESTIONALE_CONFIG_JSON'    => $root . '/reservations/app/config2.json',
        'GESTIONALE_DEV_ALLOW_HTTP' => '1',
    ])
);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
});

// ── HTTP helper ───────────────────────────────────────────
/** @return array{0: int, 1: array|null} status code and decoded JSON body */
function send(string $url, string $method, string $body, array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 60,
    ]]);
    $response = @file_get_contents($url, false, $context);
    $status   = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) {
            $status = (int) $mm[1];
        }
    }

    return [$status, $response === false ? null : json_decode($response, true)];
}

/** A correctly signed request. $ts and $nonce can be overridden to build bad ones. */
function signedPost(string $url, string $secret, ?int $ts = null, ?string $nonce = null, ?string $rawOverride = null): array
{
    $raw = $rawOverride ?? json_encode(['ts' => $ts ?? time(), 'nonce' => $nonce ?? bin2hex(random_bytes(16))]);

    return send($url, 'POST', $raw, ['Content-Type: application/json', 'X-Signature: ' . hash_hmac('sha256', $raw, $secret)]);
}

$failures = 0;
function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    $ok = ($actual === $expected);
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label
        . ($ok ? '' : ' (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')')
        . PHP_EOL;
}

// Wait until the server answers (a GET is refused with 405, which proves PHP is running).
for ($i = 0; $i < 50 && send($url, 'GET', '')[0] === 0; $i++) {
    usleep(100_000);
}

$clearLog = static fn () => $pdo->exec('DELETE FROM auto_assign_log');
$nulled   = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM prenotazioni WHERE Active = 'Y' AND Piazzola IS NULL")->fetchColumn();

echo "Requests that must be refused (nothing reaches the database)\n";
check('GET -> 405', send($url, 'GET', '')[0], 405);
check('POST without signature -> 401', send($url, 'POST', '{"ts":1,"nonce":"0123456789abcdef"}')[0], 401);
check('POST with a wrong signature -> 401', send($url, 'POST', '{"ts":1,"nonce":"0123456789abcdef"}', ['X-Signature: ' . str_repeat('0', 64)])[0], 401);
check('signed 10 minutes ago -> 401', signedPost($url, $secret, time() - 600)[0], 401);
check('signed 10 minutes in the future -> 401', signedPost($url, $secret, time() + 600)[0], 401);
check('2 KB body -> 413', send($url, 'POST', str_repeat('x', 2048), ['X-Signature: ' . str_repeat('0', 64)])[0], 413);
check('signed but not JSON -> 400', signedPost($url, $secret, null, null, 'hello')[0], 400);
check('the refusals above changed nothing: no audit row', (int) ($pdo->query("SHOW TABLES LIKE 'auto_assign_log'")->fetchColumn() ? $pdo->query('SELECT COUNT(*) FROM auto_assign_log')->fetchColumn() : 0), 0);

echo "\nDry run (AUTOASSIGN_DRY_RUN=1): everything is computed, nothing is saved\n";
setSwitches($envFile, $originalEnv, ['AUTOASSIGN_DRY_RUN' => '1']);
$pdo->exec("UPDATE prenotazioni SET Piazzola = NULL WHERE Active = 'Y' ORDER BY id_prenotazione LIMIT 3");
$before = $nulled();
check('setup: at least 3 reservations without a pitch', $before >= 3, true);
$configBefore = file_get_contents($root . '/reservations/app/config2.json');
$nonce = bin2hex(random_bytes(16));
[$status, $body] = signedPost($url, $secret, null, $nonce);
check('dry run -> 200', $status, 200);
check('dry run: answer says dryRun', $body['dryRun'] ?? null, true);
check('dry run: it saw the work to do (changed >= 3)', ($body['changed'] ?? 0) >= 3, true);
check('dry run: no pitch was saved', $nulled(), $before);
check('dry run: config2.json untouched', file_get_contents($root . '/reservations/app/config2.json'), $configBefore);
check('dry run: the audit row says dry_run=1, status ok', $pdo->query('SELECT CONCAT(status, dry_run) FROM auto_assign_log ORDER BY id DESC LIMIT 1')->fetchColumn(), 'ok1');

echo "\nReplay and rate limit\n";
check('the same signed request again -> 409 (nonce already used)', signedPost($url, $secret, null, $nonce)[0], 409);
check('a new request right after the last run -> 429', signedPost($url, $secret)[0], 429);

echo "\nReal run (AUTOASSIGN_DRY_RUN=0)\n";
setSwitches($envFile, $originalEnv, ['AUTOASSIGN_DRY_RUN' => '0']);
$clearLog();
[$status, $body] = signedPost($url, $secret);
check('real run -> 200', $status, 200);
check('real run: answer says dryRun=false', $body['dryRun'] ?? null, false);
check('real run: the blank pitches are filled again', $nulled(), 0);
$row = $pdo->query('SELECT status, dry_run, summary FROM auto_assign_log ORDER BY id DESC LIMIT 1')->fetch();
check('real run: audit row ok, not dry', [$row['status'], (int) $row['dry_run']], ['ok', 0]);
$summary = json_decode((string) $row['summary'], true);
check('real run: the audit row records who moved where (>= 3 changes)', count($summary['changes'] ?? []) >= 3, true);
check('real run: pitches written are recorded in auto_assignments', (int) $pdo->query('SELECT COUNT(*) FROM auto_assignments')->fetchColumn() > 0, true);

$clearLog();
[$status, $body] = signedPost($url, $secret);
check('second real run -> 200', $status, 200);
check('second real run: nothing left to change (idempotent)', $body['changed'] ?? null, 0);

echo "\nTwo runs at once: the second one steps aside\n";
$clearLog();
$pdo->query("SELECT GET_LOCK('auto_assign', 0)")->fetchColumn();   // this connection plays "another run in progress"
[$status, $body] = signedPost($url, $secret);
$pdo->query("SELECT RELEASE_LOCK('auto_assign')")->fetchColumn();
check('lock held elsewhere -> 200 with status busy', [$status, $body['status'] ?? null], [200, 'busy']);
check('busy run: audit row status busy', $pdo->query('SELECT status FROM auto_assign_log ORDER BY id DESC LIMIT 1')->fetchColumn(), 'busy');

echo "\nFail closed: a broken pitch_freezes.json stops the run\n";
$freezeFile = $root . '/gestionale_data/pitch_freezes.json';   // where pitchFreezePath() points by default
$hadFreeze  = is_file($freezeFile) ? file_get_contents($freezeFile) : null;
is_dir(dirname($freezeFile)) || mkdir(dirname($freezeFile), 0775, true);
file_put_contents($freezeFile, '{ this is not json');
$clearLog();
$pdo->exec("UPDATE prenotazioni SET Piazzola = NULL WHERE Active = 'Y' ORDER BY id_prenotazione LIMIT 2");
$before = $nulled();
[$status, $body] = signedPost($url, $secret);
check('broken freeze file -> 500, body is just {"ok":false}', [$status, $body], [500, ['ok' => false]]);
check('broken freeze file: nothing was written', $nulled(), $before);
check('broken freeze file: the audit row says error', $pdo->query('SELECT status FROM auto_assign_log ORDER BY id DESC LIMIT 1')->fetchColumn(), 'error');
$hadFreeze === null ? @unlink($freezeFile) : file_put_contents($freezeFile, $hadFreeze);
$clearLog();
signedPost($url, $secret);   // leave the dev database in order again
check('after repairing the file the run works and fills the pitches again', $nulled(), 0);

echo "\nKill switch (AUTOASSIGN_ENABLED=0)\n";
setSwitches($envFile, $originalEnv, ['AUTOASSIGN_ENABLED' => '0']);
$clearLog();
check('switched off -> 503', signedPost($url, $secret)[0], 503);
check('switched off: no audit row (refused before the database)', (int) $pdo->query('SELECT COUNT(*) FROM auto_assign_log')->fetchColumn(), 0);

$clearLog();
$restore();
echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
