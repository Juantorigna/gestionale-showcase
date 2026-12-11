<?php
declare(strict_types=1);

// ============================================================
//  test_rules.php — The availability rules of 29/11/2026, end to end on the DEV database (DEV only)
//  Location : dev/test_rules.php
//  Usage    : dev/setup.sh            (once: creates the dev database and dev/.root)
//             php dev/test_rules.php
//
//  What it covers (README, "Blocking dates and lengths"):
//    • the last own pitch is kept back while nothing above it is free   (scenario "lastpitch")
//    • night entries: a blocked day refuses only the stays that sleep   (scenario "limits")
//    • departure limits: the latest time a stay may leave, one hour before the next guest arrives
//                                                                       (scenarios "limits", "fullday")
//    • arrival hours on a hand-over day                                 (scenarios "handover", "handover-earlier")
//    • a night line deleted in Blocco Date stays deleted                (scenario "limits")
//
//  How: for each scenario it (1) loads the scenario into the dev database (dev/scenario.php), (2) runs the REAL
//  engine (engineRun) and writes config2.json of the dev root, (3) compares what the engine wrote with the answer worked
//  out BY HAND (the comment of the scenario in dev/scenario.php), (4) tries real bookings through dev/add_reservations.php
//  --like-form, which applies the same checks as the public form to that config2.json.
//
//  It changes the DEV database and dev/.root/reservations/app/config2.json (the blocks of "auto"). Restore the random fake
//  data afterwards with dev/setup.sh --reset. Same guard as dev/seed.php: localhost and a name ending _dev, or it refuses.
//
//  Why a separate script from tests/pitch_availability_test.php: that one tests the rules on lists of stays in memory;
//  this one proves the pieces work on a database: the reservations and guests as the engine reads them, the file it writes,
//  and the form's checks on that file.
// ============================================================

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$repo = dirname(__DIR__);
$root = getenv('GESTIONALE_ROOT') ?: $repo . '/dev/.root';

// ── Safety: dev database only ─────────────────────────────
$dbEnv = [];
foreach (file($root . '/db.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $dbEnv[trim($k)] = trim($v);
    }
}
if (!in_array($dbEnv['DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true) || !str_ends_with($dbEnv['DB_NAME'] ?? '', '_dev')) {
    fwrite(STDERR, "Refusing: this script changes data and runs only against a local database whose name ends with _dev (run dev/setup.sh first).\n");
    exit(3);
}

date_default_timezone_set('Europe/Rome');
putenv('GESTIONALE_ROOT=' . $root);   // where config2.json and the freeze file are looked for (config_store.php, pitch_freeze.php)
define('GESTIONALE_ROOT', $root);
require_once $repo . '/app/includes/pitch_engine.php';   // does not run: the runner at its end starts only when the file is executed directly

$pdo = new PDO("mysql:host={$dbEnv['DB_HOST']};dbname={$dbEnv['DB_NAME']};charset=utf8mb4", $dbEnv['DB_USER'], $dbEnv['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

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

/** 'DD/MM/YYYY' of today +$n days. */
function dmy(int $n): string
{
    return date('d/m/Y', strtotime("today +{$n} days"));
}

/** Load a scenario into the dev database. */
function loadScenario(string $name): void
{
    global $repo;
    $out = shell_exec('php ' . escapeshellarg($repo . '/dev/scenario.php') . ' ' . escapeshellarg($name) . ' 2>&1');
    if (!is_string($out) || !str_contains($out, "Scenario '{$name}' loaded.")) {
        fwrite(STDERR, "Could not load scenario {$name}:\n{$out}\n");
        exit(1);
    }
}

/** Run the real engine and WRITE its blocks into config2.json of the dev root. Returns the "auto" section it computed. */
function runEngine(): array
{
    global $pdo;
    $run = engineRun($pdo, new DateTimeImmutable('now'), ['write' => true]);
    if ($run['busy'] || $run['problems'] !== [] || $run['availabilityError'] !== null || $run['availability'] === null) {
        fwrite(STDERR, 'The engine did not finish: ' . json_encode([$run['busy'], $run['problems'], $run['availabilityError']]) . "\n");
        exit(1);
    }

    return $run['availability']['auto'];
}

/** A booking through the like-form tool: [accepted?, the text it printed]. $spec = length:amps:nights:name. */
function attempt(string $spec, int $day, string $time): array
{
    global $repo, $root;
    $out = (string) shell_exec(sprintf('php %s %s --day=%d --time=%s --like-form %s 2>&1',
        escapeshellarg($repo . '/dev/add_reservations.php'), escapeshellarg($root . '/db.env'), $day, escapeshellarg($time), escapeshellarg($spec)));

    return [str_contains($out, 'Added DEV-A-') && !str_contains($out, 'REFUSED'), trim(strtok($out, "\n") ?: $out)];
}

/** A booking of SEVERAL vehicles (the same name = one group): [all accepted?, the first line it printed]. $specs = ['6.0:4:1:Rossi', ...]. */
function attemptGroup(array $specs, int $day, string $time): array
{
    global $repo, $root;
    $out = (string) shell_exec(sprintf('php %s %s --day=%d --time=%s --like-form %s 2>&1',
        escapeshellarg($repo . '/dev/add_reservations.php'), escapeshellarg($root . '/db.env'), $day, escapeshellarg($time),
        implode(' ', array_map('escapeshellarg', $specs))));

    return [substr_count($out, 'Added DEV-A-') === count($specs) && !str_contains($out, 'REFUSED'), trim(strtok($out, "\n") ?: $out)];
}

/** Lengths of the rules that carry a given time window, sorted as strings. */
function lengthsWith(array $auto, string $startDate, string $endDate, ?string $start, ?string $end): array
{
    $found = [];
    foreach ($auto['lengthRestrictions'] as $r) {
        if ($r['startDate'] === $startDate && $r['endDate'] === $endDate && ($r['startTime'] ?? null) === $start && ($r['endTime'] ?? null) === $end) {
            $found[] = $r['length'];
        }
    }
    sort($found);

    return $found;
}

$configPath = configStorePath();
$formLengths = array_values(array_unique(availabilityFormLengths()));

// ════════════════════════════════════════════════════════════
echo "── Scenario limits: the manager's 4th -> 5th case (9 m pitches free tomorrow night, taken the day after tomorrow at 15:30)\n";
loadScenario('limits');
$auto = runEngine();
check('the 6 m class (5.6 5.8 6.0 m): ONE night entry for the nights of day 2 and 3, 19:16-23:59',
    lengthsWith($auto, dmy(2), dmy(3), '19:16', '23:59'), ['5.6', '5.8', '6.0']);
check('the 9 m class (7.6 7.8 8.0 m): the nights of day 2 and 3, and day 4 too (its guests leave at 19:30, after reception closes: blocked all day)',
    lengthsWith($auto, dmy(2), dmy(4), '19:16', '23:59'), ['7.6', '7.8', '8.0']);
check('...no other length has a night entry (7.2 and 7.4 m keep their own 7.5 m pitches; 5.0-5.4 m and 6.2-7.0 m have free pitches)',
    array_values(array_unique(array_column(array_filter($auto['lengthRestrictions'], fn (array $r): bool => ($r['startTime'] ?? '') === '19:16'), 'length'))),
    ['5.6', '5.8', '6.0', '7.6', '7.8', '8.0']);
check('...so the 9 m class has no timed block on day 4 (no pitch is empty while reception is open)', lengthsWith($auto, dmy(4), dmy(4), '09:15', '19:30'), []);
check('the 6 m class: its two own pitches empty on day 4 at 18:00 -> a timed block 09:15-18:00 for 5.6 5.8 6.0 m only (arrival from 18:00)',
    lengthsWith($auto, dmy(4), dmy(4), '09:15', '18:00'), ['5.6', '5.8', '6.0']);
check('no full date (other lengths are free)', $auto['arrivalDisabledDates'], []);
check('departure limits: on day 2, 5.6 5.8 6.0 7.6 7.8 8.0 m must leave by 14:30 (15:30 minus one hour), nobody else',
    $auto['departureLimits'] ?? null, array_map(fn (string $l): array => ['date' => dmy(2), 'length' => $l, 'latest' => '14:30'], ['5.6', '5.8', '6.0', '7.6', '7.8', '8.0']));
check('the store accepts what the engine wrote', configValidateAuto(['updatedAt' => 'x'] + $auto), null);
check('...and it is in the file the form reads', configRead($configPath)['auto']['departureLimits'] ?? null, $auto['departureLimits'] ?? null);

[$ok, $text] = attempt('7.8:4:1:T1', 1, '11:00');
check('form: 7.8 m arrives tomorrow 11:00, leaves day 2 11:00 -> accepted', $ok, true);
[$ok, $text] = attempt('7.8:4:1:T2', 1, '14:30');
check('form: 7.8 m arrives tomorrow 14:30 -> accepted (leaving exactly at the limit is allowed)', $ok, true);
[$ok, $text] = attempt('7.8:4:1:T3', 1, '14:45');
check('form: 7.8 m arrives tomorrow 14:45 -> refused by the departure limit', [$ok, str_contains($text, 'must leave on ' . dmy(2) . ' by 14:30')], [false, true]);
[$ok, $text] = attempt('7.8:4:1:T4', 1, '17:00');
check('form: 7.8 m arrives tomorrow 17:00 (the manager\'s example) -> refused', $ok, false);
[$ok, $text] = attempt('7.8:4:3:T5', 1, '11:00');
check('form: 7.8 m arrives tomorrow 11:00 for THREE nights (sleeps day 2 and 3) -> refused by the night entry', [$ok, str_contains($text, '19:16-23:59')], [false, true]);
[$ok, $text] = attempt('7.8:4:1:T8', 4, '12:00');
check('form: 7.8 m arrives on day 4 at 12:00 -> refused (blocked all day: nobody is out before 19:30)', [$ok, str_contains($text, '19:16-23:59')], [false, true]);
[$ok, $text] = attempt('7.8:4:1:T6', 2, '12:00');
check('form: 7.8 m arrives on day 2 (the full day) -> refused', $ok, false);
[$ok, $text] = attempt('7.2:4:1:T7', 1, '17:00');
check('form: 7.2 m arrives tomorrow 17:00 -> accepted (another class, its own pitches are free)', $ok, true);

// The 6 m class on day 4: arrivals only from 18:00 (the two own pitches empty at 18:00).
[$ok, $text] = attempt('6.0:4:1:S1', 4, '17:59');
check('form: 6.0 m arrives on day 4 at 17:59 -> refused by the 09:15-18:00 block', [$ok, str_contains($text, '09:15-18:00')], [false, true]);
[$ok, $text] = attempt('5.8:4:1:S2', 4, '17:00');
check('form: 5.8 m arrives on day 4 at 17:00 -> refused (same bucket as 6.0 m)', $ok, false);
[$ok, $text] = attempt('6.0:4:1:S3', 4, '18:00');
check('form: 6.0 m arrives on day 4 at 18:00 -> accepted', $ok, true);
[$ok, $text] = attempt('6.0:4:1:S4', 4, '18:15');
check('form: 6.0 m arrives on day 4 at 18:15 -> accepted', $ok, true);
[$ok, $text] = attempt('6.2:4:1:S5', 4, '10:00');
check('form: 6.2 m arrives on day 4 at 10:00 -> accepted (another class)', $ok, true);
[$ok, $text] = attempt('6.0:4:1:S6', 1, '14:45');
check('form: 6.0 m arrives tomorrow 14:45, leaves day 2 -> refused by the departure limit', [$ok, str_contains($text, 'must leave on ' . dmy(2) . ' by 14:30')], [false, true]);

// The manager deletes the night line in Blocco Date (bUI records it WITH its times): the engine must not write it again.
$manual = array_diff_key(configRead($configPath), ['auto' => 1]);
$manual['autoDismissed'] = ['dates' => [], 'hours' => [], 'lengths' => array_map(
    fn (string $l): array => ['startDate' => dmy(2), 'endDate' => dmy(3), 'length' => $l, 'startTime' => '19:16', 'endTime' => '23:59'], ['5.6', '5.8', '6.0', '7.6', '7.8', '8.0'])];
configSaveManual($configPath, $manual);
check('the manager deletes the night line: it leaves the file at once', lengthsWith(configRead($configPath)['auto'], dmy(2), dmy(3), '19:16', '23:59'), []);
$auto = runEngine();
check('...and the next engine run does not write it again', lengthsWith($auto, dmy(2), dmy(3), '19:16', '23:59'), []);
$manual['autoDismissed'] = ['dates' => [], 'hours' => [], 'lengths' => []];   // put things back
configSaveManual($configPath, $manual);

// ════════════════════════════════════════════════════════════
echo "\n── Scenario double: a 6 m vehicle may sleep on the 1st and leave by 14:30 on the 2nd; no 7.6+ m on the 1st or the 2nd\n";
loadScenario('double');
$auto = runEngine();
check('7.6 7.8 8.0 m: a night entry from today to day 2 (the 9 m guests on site leave on day 3)', lengthsWith($auto, dmy(0), dmy(2), '19:16', '23:59'), ['7.6', '7.8', '8.0']);
check('5.6 5.8 6.0 m: a night entry on day 2 only (the night of day 1 is open)', lengthsWith($auto, dmy(2), dmy(2), '19:16', '23:59'), ['5.6', '5.8', '6.0']);
check('both classes wait for 11:00 on day 3, when their guests leave', lengthsWith($auto, dmy(3), dmy(3), '09:15', '11:00'), ['5.6', '5.8', '6.0', '7.6', '7.8', '8.0']);
check('departure limits: the 6 m class must leave by 14:30 on day 2 (the next guest comes at 15:30); the 9 m class has none',
    $auto['departureLimits'] ?? null, array_map(fn (string $l): array => ['date' => dmy(2), 'length' => $l, 'latest' => '14:30'], ['5.6', '5.8', '6.0']));

[$ok, $text] = attempt('6.0:4:1:D1', 1, '14:30');
check('form: 6.0 m arrives on the 1st at 14:30, leaves the 2nd -> accepted', $ok, true);
[$ok, $text] = attempt('6.0:4:1:D2', 1, '14:45');
check('form: 6.0 m arrives on the 1st at 14:45 -> refused by the departure limit', [$ok, str_contains($text, 'must leave on ' . dmy(2) . ' by 14:30')], [false, true]);
[$ok, $text] = attempt('6.0:4:1:D3', 2, '11:00');
check('form: 6.0 m arrives on the 2nd -> refused (the class is full that night)', $ok, false);
[$ok, $text] = attempt('7.8:4:1:D4', 1, '11:00');
check('form: 7.8 m arrives on the 1st -> refused', $ok, false);
[$ok, $text] = attempt('7.8:4:1:D5', 2, '11:00');
check('form: 7.8 m arrives on the 2nd -> refused', $ok, false);
[$ok, $text] = attemptGroup(['6.0:4:1:Rossi', '6.0:4:1:Rossi'], 1, '11:00');
check('form: TWO 6.0 m vehicles, the 1st at 11:00 -> the 2nd: accepted', $ok, true);
[$ok, $text] = attemptGroup(['6.0:4:1:Bianchi', '6.0:4:1:Bianchi'], 1, '14:45');
check('form: TWO 6.0 m vehicles, the 1st at 14:45 -> refused by the departure limit', [$ok, str_contains($text, 'by 14:30')], [false, true]);
[$ok, $text] = attemptGroup(['6.0:4:1:Verdi', '7.8:4:1:Verdi'], 1, '11:00');
check('form: 6.0 + 7.8 m, the 1st at 11:00 -> the whole booking is refused (7.8 m)', $ok, false);
[$ok, $text] = attemptGroup(['6.0:4:1:Neri', '5.4:4:1:Neri'], 1, '14:45');
check('form: 6.0 + 5.4 m, the 1st at 14:45 -> refused (6.0 m has the limit, the booking goes as a whole)', $ok, false);
[$ok, $text] = attemptGroup(['5.4:4:1:Gialli', '5.4:4:1:Gialli'], 1, '14:45');
check('form: TWO 5.4 m vehicles, the 1st at 14:45 -> accepted (that class has no limit)', $ok, true);

// ════════════════════════════════════════════════════════════
echo "\n── Scenario lastpitch: ONE 7.5 m pitch empty tomorrow, no 9 m pitch free; two 5.5 m pitches empty at 11:00\n";
loadScenario('lastpitch');
$auto = runEngine();
check('today every pitch is taken: a full date', $auto['arrivalDisabledDates'], [dmy(0)]);
$blocked = lengthsWith($auto, dmy(1), dmy(2), '19:16', '23:59');
check('7.2 and 7.4 m are blocked for tomorrow night and the next (one own pitch, nothing above: the last is kept back)', array_values(array_intersect($blocked, ['7.2', '7.4'])), ['7.2', '7.4']);
check('5.0 5.2 5.4 m stay open (two own pitches); every other length is blocked', $blocked, ['5.6', '5.8', '6.0', '6.2', '6.4', '6.6', '6.8', '7.0', '7.2', '7.4', '7.6', '7.8', '8.0']);
check('5.0-5.4 m accept arrivals only from 11:00, when the two pitches empty', $auto['arrivalTimeRestrictions'] ?? null, [dmy(1) => [['start' => '11:00', 'end' => '19:15']]]);
check('no departure limits (the night before is full)', array_key_exists('departureLimits', $auto), false);

[$ok, $text] = attempt('7.4:4:1:L1', 1, '12:00');
check('form: 7.4 m arrives tomorrow 12:00 -> refused (a 7.5 m pitch is empty, but it is the last)', $ok, false);
[$ok, $text] = attempt('7.0:4:1:L2', 1, '12:00');
check('form: 7.0 m -> refused (its 7 m pitches are taken, the single 7.5 m pitch is the reserve)', $ok, false);
[$ok, $text] = attempt('5.4:4:1:L3', 1, '12:00');
check('form: 5.4 m arrives tomorrow 12:00 -> accepted', $ok, true);
[$ok, $text] = attempt('5.4:4:1:L4', 1, '10:00');
check('form: 5.4 m arrives tomorrow 10:00 -> refused (arrivals only from 11:00)', [$ok, str_contains($text, 'outside the allowed ranges')], [false, true]);

// ════════════════════════════════════════════════════════════
echo "\n── Scenario fullday: everything booked from the day after tomorrow at 13:30 (two nights), leaving at 13:30 on day 4\n";
loadScenario('fullday');
$auto = runEngine();
check('the nights of day 2 and 3 are full for every length: full dates', $auto['arrivalDisabledDates'], [dmy(2), dmy(3)]);
check('...so there are no length entries', $auto['lengthRestrictions'], []);
check('every length has a departure limit on day 2: 12:30 (13:30 minus one hour)',
    $auto['departureLimits'] ?? null, array_map(fn (string $l): array => ['date' => dmy(2), 'length' => $l, 'latest' => '12:30'], $formLengths));
check('on day 4 every pitch empties at 13:30: arrivals only from 13:30, every length', $auto['arrivalTimeRestrictions'] ?? null, [dmy(4) => [['start' => '13:30', 'end' => '19:15']]]);

[$ok, $text] = attempt('6.2:4:1:F1', 1, '11:00');
check('form: arrives tomorrow 11:00, leaves day 2 11:00 (a full date, but leaving is allowed) -> accepted', $ok, true);
[$ok, $text] = attempt('6.2:4:1:F2', 1, '13:00');
check('form: arrives tomorrow 13:00, leaves day 2 13:00 (after 12:30) -> refused by the departure limit', [$ok, str_contains($text, 'by 12:30')], [false, true]);
[$ok, $text] = attempt('6.2:4:1:F3', 2, '11:00');
check('form: arrives on day 2 (a full date) -> refused', $ok, false);
[$ok, $text] = attempt('6.2:4:1:F4', 4, '10:00');
check('form: arrives on day 4 at 10:00 -> refused (arrivals only from 13:30)', $ok, false);
[$ok, $text] = attempt('6.2:4:1:F5', 4, '14:00');
check('form: arrives on day 4 at 14:00 -> accepted', $ok, true);

// ════════════════════════════════════════════════════════════
echo "\n── Scenario handover: every pitch taken today; tomorrow nine guests (two of the 9 m and 7.5 m classes) leave at 16:15\n";
loadScenario('handover');
$auto = runEngine();
check('today is a full date', $auto['arrivalDisabledDates'], [dmy(0)]);
check('no length entries: every class has two empty own pitches at 16:15', $auto['lengthRestrictions'], []);
check('tomorrow: arrivals only from 16:15, the same for every length', $auto['arrivalTimeRestrictions'] ?? null, [dmy(1) => [['start' => '16:15', 'end' => '19:15']]]);
loadScenario('handover-earlier');
$auto = runEngine();
check('the guests announce 14:30: the arrival range moves to 14:30', $auto['arrivalTimeRestrictions'] ?? null, [dmy(1) => [['start' => '14:30', 'end' => '19:15']]]);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
