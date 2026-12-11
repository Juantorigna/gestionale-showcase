<?php
declare(strict_types=1);

// ============================================================
//  add_reservations.php — Add a few reservations "now" to the DEV database
//  Location : dev/add_reservations.php
//
//  Usage    : php dev/add_reservations.php <path-to-dev-db.env> [options] <spec> [<spec> ...]
//             spec = length:amps:nights[:name]
//             --day=N        arrival N days from today (default 0 = today at the next full hour)
//             --time=HH:MM   arrival time when --day is used (default 14:00)
//             --like-form    behave like the public booking form: apply the blocks of config2.json
//                            (hand-made AND automatic) and refuse a booking the form would refuse.
//                            A refused booking is NOT inserted, exactly as in production. The row gets a departure at the
//                            ARRIVAL's time of day (a stay is counted in 24-hour periods; the real form stores the departure
//                            as a date only, midnight, so staff's later edit or this tool gives the engine the real overlap).
//                            It also applies the engine's departure limits (auto.departureLimits), like findDepartureLimit()
//                            of new_one3.html, on the arrival's time of day.
//
//  Examples : php dev/add_reservations.php dev/.root/db.env 5.4:4:2 7.6:10:1 6.2:4:3
//             php dev/add_reservations.php dev\.root\db.env 8.0:4:2:Rossi 7.6:4:2:Rossi
//             php dev/add_reservations.php dev/.root/db.env --day=1 --like-form 5.4:4:1 5.6:4:2
//
//  What it does: like a customer booking on the public form, it inserts reservations
//  WITHOUT a pitch. Arrival is today, at the next full hour (23:00 at the latest);
//  departure is `nights` days later at 10:00. Vehicles given the same name arrive on
//  the same dates, so the engine treats them as one booking (group). Without a name
//  each vehicle gets its own ("Added 1", "Added 2", ...).
//
//  It only ADDS rows; nothing is deleted. Same safety guard as seed.php: it refuses
//  anything but localhost with a database name ending _dev.
// ============================================================

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$envPath = $argv[1] ?? '';
$options = [];
$specs   = [];
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--')) {
        [$key, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, true);
        $options[$key] = $value;
    } else {
        $specs[] = $arg;
    }
}
if (!is_file($envPath) || $specs === []) {
    exit("Usage: php dev/add_reservations.php <path-to-dev-db.env> [--day=N] [--time=HH:MM] [--like-form] <length:amps:nights[:name]> ...\n");
}
$day      = isset($options['day']) ? (int) $options['day'] : 0;
$time     = isset($options['time']) && is_string($options['time']) ? $options['time'] : '14:00';
$likeForm = isset($options['like-form']);
if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
    exit("Bad --time '{$time}'. Expected HH:MM.\n");
}

$env = [];
foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v);
    }
}
if (!in_array($env['DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true)
    || !str_ends_with($env['DB_NAME'] ?? '', '_dev')) {
    exit("Refusing: DB_HOST must be localhost and DB_NAME must end with _dev.\n");
}

date_default_timezone_set('Europe/Rome');
$pdo = new PDO(
    "mysql:host={$env['DB_HOST']};dbname={$env['DB_NAME']};charset=utf8mb4",
    $env['DB_USER'],
    $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

// Arrival: with --day, that day at --time; otherwise the next full hour today (23:00 at the latest).
if (isset($options['day'])) {
    $arrival = date('Y-m-d', strtotime("today +{$day} days")) . " {$time}:00";
} else {
    $hour    = min(23, (int) date('G') + 1);
    $arrival = date('Y-m-d') . sprintf(' %02d:00:00', $hour);
}

// ── --like-form: the public form's rules, ported from reservations/main/new_one3.html ──────────
// The real form checks these in the visitor's browser before anything reaches the database, so a
// refused booking never exists as a row. This does the same check here, against the same merged
// view of config2.json that reservations/main/config2.php gives the form.
if ($likeForm) {
    require_once dirname(__DIR__) . '/app/includes/config_store.php';
    $configPath = getenv('GESTIONALE_CONFIG_JSON') ?: dirname((string) realpath($envPath)) . '/reservations/app/config2.json';
    try {
        $config = configMerged(configRead($configPath));
    } catch (ConfigStoreException $e) {
        exit('Cannot read config2.json (' . $configPath . "): " . $e->getMessage() . "\n");
    }
}

/** 'YYYY-MM-DD HH:MM:SS' to 'DD/MM/YYYY'. */
function formDmy(string $dateTime): string
{
    return substr($dateTime, 8, 2) . '/' . substr($dateTime, 5, 2) . '/' . substr($dateTime, 0, 4);
}

/** Port of doesRestrictionBlockStay(): does this length rule block a stay? */
function formRuleBlocks(array $rule, string $arrival, string $departure): bool
{
    $toIso = fn (string $dmy): string => substr($dmy, 6, 4) . '-' . substr($dmy, 3, 2) . '-' . substr($dmy, 0, 2);
    $rStart = $toIso($rule['startDate']);
    $rEnd   = $toIso($rule['endDate']);
    $arrDay = substr($arrival, 0, 10);
    $depDay = substr($departure, 0, 10);
    if ($arrDay > $rEnd || $depDay < $rStart) {
        return false;
    }
    if (empty($rule['startTime']) || empty($rule['endTime'])) {
        return true;   // no time window: whole-day block
    }
    for ($d = max($rStart, $arrDay); $d <= min($rEnd, $depDay); $d = date('Y-m-d', strtotime("$d +1 day"))) {
        $from  = $d === $arrDay ? substr($arrival, 11, 5) : '00:00';
        $until = $d === $depDay ? substr($departure, 11, 5) : '23:59';
        if ($from < $rule['endTime'] && $until > $rule['startTime']) {
            return true;
        }
    }
    return false;
}

/** Why the public form would refuse this stay, or null when it would accept it. */
function formRefusal(array $config, float $length, string $arrival, string $departure): ?string
{
    $arrDmy = formDmy($arrival);
    $time   = substr($arrival, 11, 5);

    $nights = (int) round((strtotime(substr($departure, 0, 10)) - strtotime(substr($arrival, 0, 10))) / 86400);
    if ($nights > 9) {
        return 'longer than 9 days';
    }
    $ga = $config['globalAvailability'] ?? null;
    if (is_array($ga) && isset($ga['start'], $ga['end']) && ($time < $ga['start'] || $time > $ga['end'])) {
        return "arrival time {$time} outside reception hours {$ga['start']}-{$ga['end']}";
    }
    $ranges = $config['arrivalTimeRestrictions'][$arrDmy] ?? null;
    if (is_array($ranges) && $ranges !== []) {
        $ok = false;
        foreach ($ranges as $r) {
            $ok = $ok || ($time >= $r['start'] && $time <= $r['end']);
        }
        if (!$ok) {
            return "arrival time {$time} outside the allowed ranges of {$arrDmy}";
        }
    }
    // Walk the days of the stay like checkRangeForDisabledDates().
    for ($d = substr($arrival, 0, 10); $d <= substr($departure, 0, 10); $d = date('Y-m-d', strtotime("$d +1 day"))) {
        $dmy   = formDmy($d . ' 00:00:00');
        $first = $d === substr($arrival, 0, 10);
        $last  = $d === substr($departure, 0, 10);
        if ($first && in_array($dmy, $config['arrivalDisabledDates'] ?? [], true)) {
            return "arrival not allowed on {$dmy}";
        }
        if (!$first && !$last && in_array($dmy, $config['arrivalDisabledDates'] ?? [], true)) {
            return "fully booked on {$dmy}";
        }
        if ($last && !$first && in_array($dmy, $config['departureDisabledDates'] ?? [], true)) {
            return "departure not allowed on {$dmy}";
        }
    }
    foreach ($config['lengthRestrictions'] ?? [] as $rule) {
        if (abs((float) $rule['length'] - $length) < 0.001 && formRuleBlocks($rule, $arrival, $departure)) {
            $window = empty($rule['startTime']) ? 'whole day' : "{$rule['startTime']}-{$rule['endTime']}";
            return sprintf('%.1f m blocked %s -> %s (%s)', $length, $rule['startDate'], $rule['endDate'], $window);
        }
    }
    // Port of findDepartureLimit(): a stay of a listed length that LEAVES on a listed date after `latest` is refused.
    // The real form holds the departure as a DATE only; a stay is counted in 24-hour periods, so the guest leaves at the time of day he
    // arrived: the time compared with `latest` is the ARRIVAL's. ('HH:MM' strings compare in time order; leaving exactly at `latest` is allowed.)
    $depDmy  = formDmy($departure);
    $depTime = substr($arrival, 11, 5);
    foreach ($config['departureLimits'] ?? [] as $limit) {
        if ($limit['date'] === $depDmy && abs((float) $limit['length'] - $length) < 0.001 && $depTime > $limit['latest']) {
            return sprintf('%.1f m must leave on %s by %s (departure %s)', $length, $depDmy, $limit['latest'], $depTime);
        }
    }
    return null;
}

// Next free number for the registration codes DEV-A-nnn.
$last = (int) $pdo->query(
    "SELECT COALESCE(MAX(CAST(SUBSTRING(`Registration Code`, 7) AS UNSIGNED)), 0)
       FROM prenotazioni WHERE `Registration Code` LIKE 'DEV-A-%'"
)->fetchColumn();

$insert = $pdo->prepare(
    "INSERT INTO prenotazioni (`Registration Code`, Name, Lunghezza, Corrente,
                               `Arrival DateTime`, `Departure DateTime`, `Timestamp`, Active)
     VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'Y')"
);

// Parse every spec first, so --like-form can refuse a whole booking (all vehicles of one name).
$bookings = [];
foreach ($specs as $i => $spec) {
    $parts = explode(':', $spec, 4);
    if (count($parts) < 3 || !is_numeric($parts[0]) || !is_numeric($parts[1]) || (int) $parts[2] < 1) {
        exit("Bad spec '{$spec}'. Expected length:amps:nights[:name], e.g. 6.2:10:2\n");
    }
    [$length, $amps, $nights] = [(float) $parts[0], (int) $parts[1], (int) $parts[2]];
    $name = $parts[3] ?? 'Added ' . ($i + 1);
    // The form sets the departure time equal to the arrival time; the older mode uses 10:00.
    $departure = date('Y-m-d', strtotime(substr($arrival, 0, 10) . " +{$nights} days")) . ($likeForm ? substr($arrival, 10) : ' 10:00:00');
    $bookings[] = ['name' => $name, 'length' => $length, 'amps' => $amps, 'departure' => $departure];
}

$refused = [];   // booking name => reason
if ($likeForm) {
    foreach ($bookings as $b) {
        $why = formRefusal($config, $b['length'], $arrival, $b['departure']);
        if ($why !== null) {
            $refused[$b['name']] = $why;   // one refused vehicle refuses its whole booking
        }
    }
}

$added = $skipped = 0;
foreach ($bookings as $b) {
    if (isset($refused[$b['name']])) {
        printf("REFUSED by the form  %-10s %.1f m  %s -> %s   (booking refused: %s)\n", $b['name'], $b['length'], $arrival, $b['departure'], $refused[$b['name']]);
        $skipped++;
        continue;
    }
    $code = sprintf('DEV-A-%03d', ++$last);
    $insert->execute([$code, $b['name'], $b['length'], (string) $b['amps'], $arrival, $b['departure']]);
    printf("Added %s  %-10s %.1f m  %2d A  %s -> %s\n", $code, $b['name'], $b['length'], $b['amps'], $arrival, $b['departure']);
    $added++;
}
if ($likeForm) {
    printf("%d added, %d refused by the form's rules.\n", $added, $skipped);
}
