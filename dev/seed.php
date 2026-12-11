<?php
declare(strict_types=1);

// ============================================================
//  seed.php — Fill the DEV database with synthetic test data
//  Location : dev/seed.php
//  Usage    : php dev/seed.php <path-to-dev-db.env>   (called by dev/setup.sh)
//             php dev/seed.php <db.env> [days=3] [staff-placed %=0]
//             Windows PowerShell: php dev/seed.php dev\.root\db.env
//             refills the data without bash (the tables must already exist).
//
//  Why synthetic data and not a copy of production:
//    Production rows are personal data (names, phones, e-mails, plates).
//    Copying them to a development machine spreads that data and is a
//    privacy risk. Fake rows have none of that, and we control them: we can
//    create exactly the situations the pitch engine must handle.
//
//  What it creates (all dates are relative to "today", so the data always
//  looks current whenever you run it):
//    registrati    12 guests currently on site
//    stanziali      4 long-term residents
//    rimessaggi     3 stored vehicles
//    usciti        15 archived guests
//    prenotazioni  45 reservations arriving over the next 3 days (see $simDays);
//                  none has a pitch yet (third argument: % already placed by staff)
//                  (Piazzola NULL) -> these are the rows the engine assigns.
//
//  The random generator is seeded with a fixed number, so two runs produce
//  the same data. Reproducible data makes tests and bug reports repeatable.
// ============================================================

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

// The pitch inventory and the length rules: staff place a vehicle on a pitch
// long enough for it, so the fake data must do the same.
require dirname(__DIR__) . '/app/includes/pitch_rules.php';
require dirname(__DIR__) . '/app/includes/pitch_inventory.php';
require __DIR__ . '/own_pitches.php';   // 45-49 are closed by permanent freezes, not by the code

// ── 1. Read the dev db.env ────────────────────────────────
$envPath = $argv[1] ?? '';
if (!is_file($envPath)) {
    exit("Usage: php dev/seed.php <path-to-dev-db.env>\n");
}
$env = [];
foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v);
    }
}

// ── 2. Safety guard: never seed anything but a local dev database ──
// Seeding DELETES existing rows first. If this script were ever pointed at
// production by mistake, it would wipe real data. Two independent checks make
// that impossible: the host must be this machine, and the name must end "_dev".
if (!in_array($env['DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true)
    || !str_ends_with($env['DB_NAME'] ?? '', '_dev')) {
    exit("Refusing to seed: DB_HOST must be localhost and DB_NAME must end with _dev.\n");
}

$pdo = new PDO(
    "mysql:host={$env['DB_HOST']};dbname={$env['DB_NAME']};charset=utf8mb4",
    $env['DB_USER'],
    $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

mt_srand(41);   // fixed seed -> reproducible data

// ── 3. Helpers ────────────────────────────────────────────

/**
 * Insert one row into $table. The five tables have different columns, so we
 * ask the database which columns exist and keep only those from $row. That
 * way one generic row description can feed every table.
 */
function insertRow(PDO $pdo, string $table, array $row): void
{
    static $columnCache = [];
    if (!isset($columnCache[$table])) {
        $columnCache[$table] = array_column($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(), 'Field');
    }
    $row  = array_intersect_key($row, array_flip($columnCache[$table]));
    $cols = '`' . implode('`, `', array_keys($row)) . '`';
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $pdo->prepare("INSERT INTO `{$table}` ({$cols}) VALUES ({$marks})")->execute(array_values($row));
}

/** Pick a random element of a list. */
function pick(array $list): mixed
{
    return $list[mt_rand(0, count($list) - 1)];
}

/**
 * Pitch bookkeeping: $busy[pitch] = list of [arrival, departure] strings.
 * Mirrors the overlap rule of app/includes/pitch_rules.php (half-open
 * intervals) so seeded data never contains two stays on one pitch at once.
 */
$busy = [];

function pitchIsFree(array $busy, int $pitch, string $arr, ?string $dep): bool
{
    $end = $dep ?? '9999-12-31 23:59:59';
    foreach ($busy[$pitch] ?? [] as [$a, $d]) {
        if ($arr < $d && $a < $end) {
            return false;
        }
    }
    return true;
}

/**
 * Reserve a random free pitch for the stay; null if none is free.
 * Only pitches long enough for the vehicle's effective length are candidates, and
 * the pitches reserved for 7.5 m and above are kept for those, as when staff choose
 * by hand (pitches 45-49 are left out: the manager uses them for other things).
 */
function takePitch(array &$busy, string $arr, ?string $dep, float $length): ?int
{
    $effective  = effectiveLengthTenths($length) ?? 0;
    $candidates = [];
    foreach (pitchInventory() as $number => $facts) {
        if (!in_array($number, DEV_OWN_PITCHES, true) && $facts['length'] >= $effective && (!$facts['protected'] || $effective >= 75)) {
            $candidates[] = $number;
        }
    }
    shuffle($candidates);   // uses the seeded mt_rand state: still reproducible
    foreach ($candidates as $p) {
        if (pitchIsFree($busy, $p, $arr, $dep)) {
            $busy[$p][] = [$arr, $dep ?? '9999-12-31 23:59:59'];
            return $p;
        }
    }
    return null;
}

$nationalities = ['IT', 'DE', 'NL', 'FR', 'CH', 'AT', 'BE', 'GB'];
$categories    = ['Camper/Van', 'Caravan'];
$lengths       = [5.0, 5.4, 5.5, 5.8, 6.0, 6.2, 6.4, 6.5, 6.6, 6.9, 7.0, 7.2, 7.4, 7.5, 8.0, 8.5];
$counter       = 0;

/** One synthetic guest. Every value is obviously fake (.invalid TLD, 000 phone). */
function makeGuest(string $prefix, int &$counter, array $nat, array $cat, array $len): array
{
    $counter++;
    $n = str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
    return [
        'Registration Code'    => "DEV-{$prefix}-{$n}",
        'Name'                 => "Test Guest {$n}",
        'Nationality'          => pick($nat),
        'Telefono'             => "+39 000 000 {$n}",
        'Mail'                 => "guest{$n}@example.invalid",
        'Quanti'               => mt_rand(1, 4),
        'Category'             => pick($cat),
        'Caravan Confirmation' => null,
        'Lunghezza'            => pick($len),
        'Plate'                => "TEST{$n}",
        'Corrente'             => (string) pick([4, 7, 10]),
        'Has Car'              => pick(['Y', 'N']),
        'Data Consent'         => 'Y',
        'Mail Sent'            => 'N',
        'Today Mail'           => 'N',
        'Active'               => 'Y',
    ];
}

/** Format a Unix timestamp as a MySQL DATETIME string. */
function dt(int $ts): string
{
    return date('Y-m-d H:i:s', $ts);
}

$today = strtotime('today');

// Length of the simulated period in days, today included. Everything that is
// not long-term (arrivals, stays, departures of guests on site) is squeezed
// into it, so the busy part of the campsite is compact and easy to assess.
// Default 3. A different value as second argument: php dev/seed.php <db.env> 10
$simDays = max(1, (int) ($argv[2] ?? 3));

// Share (0-100 %) of the reservations that already have a pitch "chosen by staff".
// The engine moves every reservation anyway (only guests on site are fixed), so this
// only shows how it treats an existing pitch. Default 0: every reservation starts
// without a pitch, as if it had just been added.
//   php dev/seed.php <db.env> 3 60
$staffPercent = max(0, min(100, (int) ($argv[3] ?? 0)));

// ── 4. Empty the tables, then insert ──────────────────────
// Pitches 45-49 stay closed the way production closes them: permanent freezes in the dev freeze file.
devEnsureOwnPitchFreezes(dirname($envPath) . '/gestionale_data');

foreach (['prenotazioni', 'registrati', 'stanziali', 'rimessaggi', 'usciti'] as $t) {
    $pdo->exec("DELETE FROM `{$t}`");
}

// The pitch engine's bookkeeping refers to reservations by code. The codes are
// reused by the fresh data, so old records must go (the table may not exist yet).
try {
    $pdo->exec('DELETE FROM `auto_assignments`');
} catch (PDOException $e) {
    // table not created yet: nothing to clear
}

// registrati: arrived 1-5 days ago, leave in 1-6 days, have a key and a pitch.
for ($i = 0; $i < 12; $i++) {
    $g   = makeGuest('R', $counter, $nationalities, $categories, $lengths);
    $arr = dt($today - mt_rand(1, 5) * 86400 + 14 * 3600);
    $dep = dt($today + mt_rand(1, $simDays) * 86400 + 10 * 3600);
    $g += [
        'Arrival DateTime' => $arr, 'Departure DateTime' => $dep,
        'Piazzola'  => takePitch($busy, $arr, $dep, (float) $g['Lunghezza']),
        'Chiavetta' => (string) (10 + $i),
        'Timestamp' => date('Y-m-d', strtotime($arr)),
    ];
    insertRow($pdo, 'registrati', $g);
}

// stanziali: long-term residents; two have no departure date at all.
for ($i = 0; $i < 4; $i++) {
    $g   = makeGuest('S', $counter, $nationalities, $categories, $lengths);
    $arr = dt($today - mt_rand(60, 400) * 86400 + 12 * 3600);
    $dep = ($i < 2) ? null : dt($today + mt_rand(60, 200) * 86400 + 10 * 3600);
    $g += [
        'Arrival DateTime' => $arr, 'Departure DateTime' => $dep,
        'Piazzola'  => takePitch($busy, $arr, $dep, (float) $g['Lunghezza']),
        'Timestamp' => date('Y-m-d', strtotime($arr)),
    ];
    insertRow($pdo, 'stanziali', $g);
}

// rimessaggi: stored vehicles, open-ended.
for ($i = 0; $i < 3; $i++) {
    $g   = makeGuest('M', $counter, $nationalities, $categories, $lengths);
    $arr = dt($today - mt_rand(30, 300) * 86400 + 12 * 3600);
    $g += [
        'Arrival DateTime' => $arr, 'Departure DateTime' => null,
        'Piazzola'  => takePitch($busy, $arr, null, (float) $g['Lunghezza']),
        'Timestamp' => date('Y-m-d', strtotime($arr)),
    ];
    insertRow($pdo, 'rimessaggi', $g);
}

// usciti: archive of guests who already left (does not occupy pitches).
for ($i = 0; $i < 15; $i++) {
    $g   = makeGuest('U', $counter, $nationalities, $categories, $lengths);
    $arr = $today - mt_rand(10, 120) * 86400 + 14 * 3600;
    $dep = $arr + mt_rand(1, 10) * 86400 - 4 * 3600;
    $g += [
        'Arrival DateTime' => dt($arr), 'Departure DateTime' => dt($dep),
        'Piazzola'        => mt_rand(1, 49),
        'Chiavetta'       => (string) mt_rand(1, 40),
        'Timestamp'       => date('Y-m-d', $arr),
        'Entry Timestamp' => dt($arr),
        'Payment Method'  => pick(['Cash', 'Card']),
        'Paid'            => 'Y',
        'Amount'          => mt_rand(2, 30) * 18,
    ];
    insertRow($pdo, 'usciti', $g);
}

// prenotazioni: reservations inside the simulated period. By default none has a pitch.
for ($i = 0; $i < 45; $i++) {
    $g      = makeGuest('P', $counter, $nationalities, $categories, $lengths);
    // Arrival day 0 .. $simDays-1; the stay ends inside the period.
    $day     = mt_rand(0, $simDays - 1);
    $nights  = mt_rand(1, max(1, $simDays - $day));
    // Arrivals today must still lie in the future, or the reservation would
    // count as a no-show that already arrived.
    $hourMin = ($day === 0) ? max(12, (int) date('G') + 1) : 12;
    $hour    = min(23, mt_rand($hourMin, max($hourMin, 20)));
    $arr     = dt($today + $day * 86400 + $hour * 3600);
    $dep     = dt(strtotime($arr) + $nights * 86400 - 4 * 3600);
    $assign = mt_rand(1, 100) <= $staffPercent;
    $g += [
        'Arrival DateTime' => $arr, 'Departure DateTime' => $dep,
        'Piazzola'  => $assign ? takePitch($busy, $arr, $dep, (float) $g['Lunghezza']) : null,
        'Timestamp' => date('Y-m-d'),
        'Total Charge' => $nights * 18,
        'Paid' => 'N',
    ];
    insertRow($pdo, 'prenotazioni', $g);
}

// ── 5. Report ─────────────────────────────────────────────
foreach (['prenotazioni', 'registrati', 'stanziali', 'rimessaggi', 'usciti'] as $t) {
    $n = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo str_pad($t, 14) . $n . " rows\n";
}
$open = (int) $pdo->query("SELECT COUNT(*) FROM prenotazioni WHERE Piazzola IS NULL")->fetchColumn();
echo "prenotazioni without a pitch (for the engine): {$open}\n";
