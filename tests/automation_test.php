<?php
declare(strict_types=1);

// ============================================================
//  automation_test.php — The request checks of the Apps Script endpoint
//
//  Run from the repository root (no database, no web server needed):
//      php tests/automation_test.php
//
//  Tests the pure functions of app/includes/automation.php: the signature, the body, the
//  timestamp window, the settings file and, above all, automationGate(), which decides the HTTP
//  status of every request that can be judged without a database. For the database steps (nonce,
//  rate limit, lock, dry run) and the real HTTP round trip run:  php dev/test_endpoint.php
// ============================================================

require dirname(__DIR__) . '/app/includes/automation.php';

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

// ── The signature is the standard HMAC-SHA256 ──
// RFC 4231, test case 2. If this passes, our function computes the same bytes as any other correct
// HMAC implementation, Apps Script's Utilities.computeHmacSha256Signature included.
check('HMAC-SHA256 matches the RFC 4231 test vector',
    automationSign('what do ya want for nothing?', 'Jefe'),
    '5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843');

$secret = str_repeat('ab', 32);   // 64 hex characters, as the settings loader requires
$now    = 1_800_000_000;
$nonce  = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';

/** A request as the endpoint would collect it, correct unless a test changes one part. */
function request(string $secret, int $ts, string $nonce, array $override = []): array
{
    $raw = json_encode(['ts' => $ts, 'nonce' => $nonce]);

    return $override + ['https' => true, 'method' => 'POST', 'raw' => $raw, 'signature' => automationSign($raw, $secret)];
}

$settings = ['secret' => $secret, 'enabled' => true, 'dryRun' => false, 'writeConfig' => true];
$gate = fn (array $req, array $s = null): array => automationGate($req, $s ?? $settings, $now);

// ── The gate: one test per rule, in the order the rules run ──
$ok = $gate(request($secret, $now, $nonce));
check('valid request passes', $ok['status'], 200);
check('valid request: body handed on', $ok['body'], ['ts' => $now, 'nonce' => $nonce]);

check('S1 plain http -> 403', $gate(request($secret, $now, $nonce, ['https' => false]))['status'], 403);
check('S2 GET -> 405', $gate(request($secret, $now, $nonce, ['method' => 'GET']))['status'], 405);
check('S2 PUT -> 405', $gate(request($secret, $now, $nonce, ['method' => 'PUT']))['status'], 405);

$big = str_repeat('x', AUTOMATION_MAX_BODY + 1);
check('S3 body of 1025 bytes -> 413 (checked before the signature)', $gate(request($secret, $now, $nonce, ['raw' => $big]))['status'], 413);
$edge = str_repeat('x', AUTOMATION_MAX_BODY);
check('S3 body of exactly 1024 bytes is not "too large" (it fails later, on the signature)', $gate(request($secret, $now, $nonce, ['raw' => $edge]))['status'], 401);

check('S4 no signature -> 401', $gate(request($secret, $now, $nonce, ['signature' => '']))['status'], 401);
check('S4 wrong signature -> 401', $gate(request($secret, $now, $nonce, ['signature' => str_repeat('0', 64)]))['status'], 401);
check('S4 signature made with another secret -> 401', $gate(request(str_repeat('cd', 32), $now, $nonce))['status'], 401);
$tampered = request($secret, $now, $nonce);
$tampered['raw'] = str_replace('"ts":' . $now, '"ts":' . ($now + 1), $tampered['raw']);
check('S4 body changed after signing -> 401', $gate($tampered)['status'], 401);
$upper = request($secret, $now, $nonce);
check('S4 hex signature in capitals is accepted (same value)', $gate(['signature' => strtoupper($upper['signature'])] + $upper)['status'], 200);

$rawNotJson = 'not json at all';
check('signed but not JSON -> 400', $gate(request($secret, $now, $nonce, ['raw' => $rawNotJson, 'signature' => automationSign($rawNotJson, $secret)]))['status'], 400);
$rawNoNonce = '{"ts":' . $now . '}';
check('signed, nonce missing -> 400', $gate(request($secret, $now, $nonce, ['raw' => $rawNoNonce, 'signature' => automationSign($rawNoNonce, $secret)]))['status'], 400);
$rawTsString = '{"ts":"' . $now . '","nonce":"' . $nonce . '"}';
check('signed, ts as text instead of a number -> 400', $gate(request($secret, $now, $nonce, ['raw' => $rawTsString, 'signature' => automationSign($rawTsString, $secret)]))['status'], 400);
$rawShortNonce = '{"ts":' . $now . ',"nonce":"abc"}';
check('signed, nonce too short -> 400', $gate(request($secret, $now, $nonce, ['raw' => $rawShortNonce, 'signature' => automationSign($rawShortNonce, $secret)]))['status'], 400);
$rawSql = '{"ts":' . $now . ',"nonce":"x\'; DROP TABLE prenotazioni;--"}';
check('signed, nonce with SQL characters -> 400', $gate(request($secret, $now, $nonce, ['raw' => $rawSql, 'signature' => automationSign($rawSql, $secret)]))['status'], 400);

check('S5 5 minutes old is still accepted', $gate(request($secret, $now - 300, $nonce))['status'], 200);
check('S5 301 seconds old -> 401', $gate(request($secret, $now - 301, $nonce))['status'], 401);
check('S5 clock 301 seconds ahead -> 401', $gate(request($secret, $now + 301, $nonce))['status'], 401);

check('S10 kill switch off -> 503', $gate(request($secret, $now, $nonce), ['enabled' => false] + $settings)['status'], 503);
check('S10 kill switch is checked AFTER the signature: an unsigned request still gets 401',
    $gate(request($secret, $now, $nonce, ['signature' => '']), ['enabled' => false] + $settings)['status'], 401);

// ── Extra fields in the body change nothing (S9) ──
$rawExtra = json_encode(['ts' => $now, 'nonce' => $nonce, 'date' => '2030-01-01', 'sql' => "1; DROP TABLE x"]);
$extra    = $gate(request($secret, $now, $nonce, ['raw' => $rawExtra, 'signature' => automationSign($rawExtra, $secret)]));
check('S9 extra fields are ignored: only ts and nonce are handed on', $extra['body'], ['ts' => $now, 'nonce' => $nonce]);

// ── Settings file ──
check('env parser: comments, blank lines, spaces, CRLF',
    automationParseEnv("# comment\r\n\r\n A = 1 \r\nB=two=2\r\nnoequals\r\n"),
    ['A' => '1', 'B' => 'two=2']);

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'automation_test_' . bin2hex(random_bytes(4));
mkdir($dir);
$envFile = $dir . DIRECTORY_SEPARATOR . 'automation.env';

file_put_contents($envFile, "AUTOASSIGN_SECRET={$secret}\nAUTOASSIGN_ENABLED=1\nAUTOASSIGN_DRY_RUN=0\nAUTOASSIGN_WRITE_CONFIG=0\n");
check('settings: everything switched on explicitly', automationLoadSettings($envFile),
    ['secret' => $secret, 'enabled' => true, 'dryRun' => false, 'writeConfig' => false]);

file_put_contents($envFile, "AUTOASSIGN_SECRET={$secret}\n");
check('settings: only a secret -> disabled, DRY RUN, config write on (a missing line never means "write")',
    automationLoadSettings($envFile), ['secret' => $secret, 'enabled' => false, 'dryRun' => true, 'writeConfig' => true]);

file_put_contents($envFile, "AUTOASSIGN_SECRET={$secret}\nAUTOASSIGN_ENABLED=yes\nAUTOASSIGN_DRY_RUN=false\n");
check('settings: "yes" does not enable and "false" does not leave dry run (only "1" / "0" count)',
    [automationLoadSettings($envFile)['enabled'], automationLoadSettings($envFile)['dryRun']], [false, true]);

foreach (['short secret' => 'AUTOASSIGN_SECRET=abc123', 'non-hex secret' => 'AUTOASSIGN_SECRET=' . str_repeat('zz', 32), 'no secret line' => 'AUTOASSIGN_ENABLED=1'] as $label => $content) {
    file_put_contents($envFile, $content . "\n");
    try {
        automationLoadSettings($envFile);
        check("settings: {$label} is refused", 'accepted', 'refused');
    } catch (AutomationException) {
        check("settings: {$label} is refused", 'refused', 'refused');
    }
}
try {
    automationLoadSettings($dir . DIRECTORY_SEPARATOR . 'missing.env');
    check('settings: missing file is refused', 'accepted', 'refused');
} catch (AutomationException) {
    check('settings: missing file is refused', 'refused', 'refused');
}

// ── A run started by a saved guest (registra.php, edit.php): automationRunAfterChange() ──
// The paths tested here never reach the database, so an uninitialised PDO object stands in for the real one.
// (A real run needs MySQL: see docs/testing_pitch_engine.md.) Server-log lines go to a file, not to the screen.
$noDb   = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
$logged = $dir . DIRECTORY_SEPARATOR . 'php.log';
ini_set('error_log', $logged);

check('after-change: no settings file -> no run, nothing thrown',
    automationRunAfterChange($noDb, $dir . DIRECTORY_SEPARATOR . 'missing.env', 'test'), 'no-settings');

file_put_contents($envFile, "AUTOASSIGN_SECRET={$secret}\nAUTOASSIGN_ENABLED=0\nAUTOASSIGN_DRY_RUN=0\n");
check('after-change: the kill switch (ENABLED=0) stops it',
    automationRunAfterChange($noDb, $envFile, 'test'), 'disabled');

file_put_contents($envFile, "AUTOASSIGN_SECRET={$secret}\nAUTOASSIGN_ENABLED=1\nAUTOASSIGN_DRY_RUN=0\n");
check('after-change: an engine failure is swallowed and reported as "failed", never thrown',
    automationRunAfterChange($noDb, $envFile, 'registra.php'), 'failed');
check('after-change: the failure is written to the server log with the caller\'s name',
    str_contains((string) @file_get_contents($logged), '[registra.php] engines failed'), true);
ini_restore('error_log');
@unlink($logged);

// ── Summary: what the audit table keeps vs what the caller sees ──
$run = [
    'busy' => false, 'saved' => ['written' => 2, 'cleared' => 0, 'unchanged' => 1, 'skipped' => 0, 'marked' => 0], 'problems' => [],
    'availabilityError' => null, 'configPath' => '/secret/path/config2.json',
    'loaded' => [
        'fixed' => [1, 2, 3], 'skipped' => ['x'], 'warnings' => [],
        'movable' => [['id' => 10, 'current' => null], ['id' => 11, 'current' => 5], ['id' => 12, 'current' => 7]],
    ],
    'decisions' => [10 => ['pitch' => 21, 'reason' => 'best fit'], 11 => ['pitch' => 5, 'reason' => 'kept'], 12 => ['pitch' => null, 'reason' => 'none']],
    'availability' => ['changed' => true, 'written' => true,
        'movedForward' => ['01/11/2026' => ['from' => [['start' => '14:15', 'end' => '19:15']], 'to' => [['start' => '16:45', 'end' => '19:15']]]],
        'auto' => [
        'arrivalDisabledDates' => ['01/01/2027'],
        'lengthRestrictions' => [
            ['startDate' => '31/10/2026', 'endDate' => '31/10/2026', 'length' => '7.6'],
            ['startDate' => '31/10/2026', 'endDate' => '31/10/2026', 'length' => '7.8'],
            ['startDate' => '07/11/2026', 'endDate' => '08/11/2026', 'length' => '8.0'],
        ],
        'arrivalTimeRestrictions' => ['01/11/2026' => [['start' => '14:15', 'end' => '19:15']]],
    ]],
];
$summary = automationSummarize($run);
check('summary: counts', [$summary['movable'], $summary['assigned'], $summary['unassigned'], $summary['blockedDates'], $summary['lengthEntries'], $summary['arrivalHoursDays']], [3, 2, 1, 1, 3, 1]);
check('summary: the audit keeps who moved where and why', $summary['changes'],
    [['id' => 10, 'from' => null, 'to' => 21, 'why' => 'best fit'], ['id' => 12, 'from' => 7, 'to' => null, 'why' => 'none']]);
check('summary: the blocks themselves, as flat lists (dates, grouped lengths, hours)', $summary['blocks'], [
    'dates'   => ['01/01/2027'],
    'lengths' => [['from' => '31/10/2026', 'to' => '31/10/2026', 'lengths' => '7.6 7.8'], ['from' => '07/11/2026', 'to' => '08/11/2026', 'lengths' => '8.0']],
    'hours'   => [['date' => '01/11/2026', 'start' => '14:15', 'end' => '19:15']],
    'movedForward' => [['date' => '01/11/2026', 'was' => '14:15-19:15', 'becomes' => '16:45-19:15']],
]);
check('summary: no departure limits, no "departures" key and a zero count', [array_key_exists('departures', $summary['blocks']), $summary['departureLimits']], [false, 0]);
$withLimits = $run;
$withLimits['availability']['auto']['departureLimits'] = [['date' => '06/12/2026', 'length' => '7.4', 'latest' => '15:30']];
$limitsSummary = automationSummarize($withLimits);
check('summary: departure limits are counted and listed as flat rows', [$limitsSummary['departureLimits'], $limitsSummary['blocks']['departures']], [1, [['date' => '06/12/2026', 'length' => '7.4', 'latest' => '15:30']]]);
$response = automationResponseFields($summary);
check('response to the caller: counts and one flag only', array_keys($response), ['movable', 'assigned', 'unassigned', 'blockedDates', 'lengthEntries', 'arrivalHoursDays', 'configWritten', 'changed']);
check('response to the caller: the blocks are not part of it', isset($response['blocks']), false);
check('response to the caller: no pitch numbers, no paths', str_contains(json_encode($response), 'secret') || isset($response['changes']), false);
check('busy run: summary is empty', automationSummarize(['loaded' => null, 'saved' => null, 'problems' => [], 'availability' => null, 'availabilityError' => null]), []);

@unlink($envFile);
@rmdir($dir);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
