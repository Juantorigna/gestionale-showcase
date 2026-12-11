<?php
declare(strict_types=1);

// ============================================================
//  scenario.php — Load a small, hand-made situation into the DEV database
//  Location : dev/scenario.php
//  Usage    : php dev/scenario.php <scenario> [path-to-dev-db.env]
//             scenarios: basics | group | blocked | overload | rearrange | rearrange-add | almost55 | almost55-add
//                        | handover | handover-earlier | extend | extend-add | sunday | street | locked
//             Pairs, run in two steps (load the first, run the engine with --write, load the
//             second, run the engine again; the second step does not empty the tables):
//               rearrange / rearrange-add  STABILITY: a longer stay arrives; the earlier
//                                          reservation keeps its pitch.
//               freed / freed-release      BETTER FIT: guests on site leave the two 6 m
//                                          pitches; a vehicle that had to use a bigger pitch
//                                          moves into its own class.
//               almost55 / almost55-add    BLOCKING: ten 5.4 m vehicles for tomorrow night block
//                                          nothing; the eleventh leaves ONE pitch free of the twelve they may use
//                                          (six 5.5 m, two 6 m, four general) and blocks 5.0 to 5.4 m.
//               handover / handover-earlier ARRIVAL HOURS: today every pitch is taken (date blocked);
//                                          tomorrow 7 guests leave at 16:15 (one own pitch per length class), so
//                                          arrivals are accepted only from 16:15 (every length).
//                                          In the second step all seven announce 14:30: the hour moves.
//               extend / extend-add        THE MANAGER'S RANGE vs THE ENGINE: today every pitch is taken; tomorrow the
//                                          guests of 14 pitches leave at 14:00 and 15 more at 16:00. Put your own
//                                          range "tomorrow 14:00-19:15" in Blocco Date: the engine leaves it alone. In the
//                                          second step the 14 who were leaving at 14:00 prolong by one night: space now
//                                          comes only from 16:00, so the engine DELETES your range and writes
//                                          16:00-19:15 in the automatic list (it keeps your 14:00 as a floor).
//
//             sunday                     WEEKLY FREEZE: pitches 17 and 30 are closed every Sunday 08:30-14:15 (the
//                                          scenario writes the freeze into dev/.root/gestionale_data/pitch_freezes.json).
//                                          A guest placed by hand on 17 for Saturday night is MOVED; a guest arriving
//                                          Sunday 13:00 cannot use 17 or 30; one arriving 14:30 takes 17. Expected
//                                          answers are in the case 'sunday' below. Delete the freeze file afterwards.
//             street                     STREET ORDER on the 9 m pitches: the longer the vehicle, the further from the street
//                                          (in a column, 17 is the furthest of 14-17). Two friends with 7.6 m vehicles sit on
//                                          17 and 16; a 9.0 m camper (length put by hand) arrives for the same days. Expected
//                                          answers are in the case 'street' below.
//             locked                     PITCH LOCK: a 5.5 m van locked by staff on 17 (a 9 m pitch) is not moved; the
//                                          same van unlocked on 16 is. Expected answers are in the case 'locked' below.
//
//             limits                     DEPARTURE LIMIT (the manager's 4th -> 5th case; "tomorrow" = the 4th): the eleven 9 m pitches are free
//                                          tomorrow night, and each gets a guest the day after tomorrow at 15:30 (two nights). Expected: 7.6, 7.8 and
//                                          8.0 m are blocked for the nights of day 2 and 3 (night entry 19:16-23:59), and a guest of those lengths may
//                                          still arrive tomorrow and leave on day 2, but only by 14:30 (one hour before 15:30): the engine writes
//                                          auto.departureLimits. Other lengths are untouched. Answers: dev/test_rules.php.
//                                          The 9 m guests leave on day 4 at 19:30, after reception closes: 7.6-8.0 m are blocked ALL DAY on day 4.
//                                        ALSO the 6 m class (5.6, 5.8, 6.0 m: one bucket): its two own pitches (18, 20) are taken until day 4 at 18:00
//                                          and the ten pitches it overflows onto until day 5, so on day 4 a 5.6-6.0 m vehicle may arrive only from 18:00.
//             double                     TWO VEHICLES, THE 1ST AND THE 2ND ("tomorrow" = the 1st): a 6 m vehicle (5.6, 5.8, 6.0 m) may sleep on the 1st and leave
//                                          on the 2nd only by 14:30 (every pitch of its class gets a guest on the 2nd at 15:30); a 7.6-8.0 m vehicle has
//                                          NO availability on the 1st or on the 2nd (the 9 m pitches hold guests until the 3rd). For trying a booking of two
//                                          vehicles in the form and with dev/add_reservations.php --like-form. Answers: dev/test_rules.php.
//             lastpitch                  LAST OWN PITCH (rule of 29/11/2026): every pitch holds a guest; tomorrow the guests of ONE 7.5 m pitch (25)
//                                          and TWO 5.5 m pitches (7, 11) leave at 11:00. Expected: from tomorrow night 7.2 and 7.4 m are blocked (one
//                                          own pitch, no 9 m pitch free) although a 7.5 m pitch is empty; 5.0-5.4 m stay open (two own pitches), with
//                                          arrivals only from 11:00. Answers: dev/test_rules.php.
//             fullday                    A DAY FULL FOR EVERY LENGTH: every pitch is booked (locked) from the day after tomorrow at 13:30 for two
//                                          nights. Expected: that day and the next are full dates (arrivalDisabledDates), a stay may still leave on
//                                          the first one but by 12:30 (limit for every length), and on the day the guests leave (13:30) arrivals are
//                                          accepted only from 13:30. Answers: dev/test_rules.php.
//
//  Why: the fake data of seed.php is random, so you cannot predict what the
//  engine should answer. A scenario is small enough to work out the correct
//  answer BY HAND from docs/auto_piazzola_rules.md, then compare it with the
//  engine's output. If they differ, either the code or your reading of the
//  rules is wrong: both are worth finding out.
//
//  It EMPTIES prenotazioni, registrati, stanziali and rimessaggi first.
//  Restore the random data afterwards with: dev/setup.sh --reset
//  Same safety guard as seed.php: localhost and a database name ending _dev.
// ============================================================

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$scenario = $argv[1] ?? '';
$envPath  = $argv[2] ?? dirname(__DIR__) . '/dev/.root/db.env';
if (!in_array($scenario, ['basics', 'group', 'blocked', 'overload', 'rearrange', 'rearrange-add', 'freed', 'freed-release', 'almost55', 'almost55-add', 'handover', 'handover-earlier', 'extend', 'extend-add', 'sunday', 'street', 'locked', 'limits', 'lastpitch', 'fullday', 'double'], true) || !is_file($envPath)) {
    exit("Usage: php dev/scenario.php <basics|group|blocked|overload|rearrange|rearrange-add|freed|freed-release|almost55|almost55-add|handover|handover-earlier|extend|extend-add|sunday|street|locked|limits|lastpitch|fullday|double> [path-to-dev-db.env]\n");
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

if (!in_array($scenario, ['rearrange-add', 'freed-release', 'almost55-add', 'handover-earlier', 'extend-add'], true)) {   // the second half of a pair keeps what is there
    foreach (['prenotazioni', 'registrati', 'stanziali', 'rimessaggi'] as $table) {
        $pdo->exec("DELETE FROM `{$table}`");
    }
}

/** Arrival "day 1" = tomorrow 14:00. $arrDay counts days from today. */
function when(int $arrDay, int $nights): array
{
    $arrival = strtotime("today +{$arrDay} days 14:00");
    return [date('Y-m-d H:i:s', $arrival), date('Y-m-d H:i:s', strtotime("today +" . ($arrDay + $nights) . " days 10:00"))];
}

/** $locked = true ticks "Non spostare da questa piazzola": the engine must leave the reservation on $pitch. */
function addReservation(PDO $pdo, string $code, string $name, float $length, int $amps, int $arrDay, int $nights, ?int $pitch = null, bool $locked = false): void
{
    [$a, $d] = when($arrDay, $nights);
    $pdo->prepare(
        "INSERT INTO prenotazioni (`Registration Code`, Name, Lunghezza, Corrente, Piazzola,
                                   `Arrival DateTime`, `Departure DateTime`, `Timestamp`, Active, `Pitch Locked`)
         VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), 'Y', ?)"
    )->execute([$code, $name, $length, (string) $amps, $pitch, $a, $d, $locked ? 'Y' : 'N']);
}

function addGuestOnSite(PDO $pdo, string $code, float $length, int $pitch, int $arrDay, int $nights): void
{
    [$a, $d] = when($arrDay, $nights);
    $pdo->prepare(
        "INSERT INTO registrati (`Registration Code`, Name, Lunghezza, Corrente, Piazzola, Chiavetta,
                                 `Arrival DateTime`, `Departure DateTime`, `Timestamp`, Active)
         VALUES (?, ?, ?, '4', ?, '1', ?, ?, CURDATE(), 'Y')"
    )->execute([$code, "On site {$code}", $length, $pitch, $a, $d]);
}

/**
 * A guest on site with exact arrival and departure date-times. Departure times matter for the arrival
 * windows: a pitch is empty only from the minute its guest leaves.
 */
function addGuestBetween(PDO $pdo, string $code, float $length, int $pitch, string $arrival, string $departure): void
{
    $pdo->prepare(
        "INSERT INTO registrati (`Registration Code`, Name, Lunghezza, Corrente, Piazzola, Chiavetta,
                                 `Arrival DateTime`, `Departure DateTime`, `Timestamp`, Active)
         VALUES (?, ?, ?, '4', ?, '1', ?, ?, CURDATE(), 'Y')"
    )->execute([$code, "On site {$code}", $length, $pitch, $arrival, $departure]);
}

/**
 * Who leaves tomorrow and when: pitch => time. Every other pitch (1-44) stays until day 3.
 * Own pitches per length class empty at 16:15 and nothing earlier, so every length opens at 16:15. Since 29/11/2026 the
 * LAST own pitch is kept back while nothing above it is free, so the 9 m and 7.5 m classes get TWO pitches each (a lone 9 m pitch
 * would block 7.6-8.0 m; a lone 7.5 m pitch would block 7.2-7.4 m, because the 9 m pitches are not free either way).
 */
const HANDOVER_LEAVING = [
    14 => '16:15', 15 => '16:15',                                                // 9 m pitches
    12 => '16:15', 19 => '16:15',                                                // 7.5 m pitches
    23 => '16:15',                                                               // 7 m pitch
    8 => '16:15', 34 => '16:15',                                                 // 6.5 m and 6.8 m pitches
    18 => '16:15',                                                               // 6 m pitch
    11 => '16:15',                                                               // 5.5 m pitch
];

/** The declared length for a pitch: the longest form length (5.0-8.0 m, step 0.2) that the pitch accepts. */
function declaredLengthFor(array $info): float
{
    require_once dirname(__DIR__) . '/app/includes/pitch_rules.php';
    $declared = 5.0;
    for ($tenths = 50; $tenths <= 80; $tenths += 2) {
        if (effectiveLengthTenths($tenths / 10) <= $info['length']) {
            $declared = $tenths / 10;
        }
    }

    return $declared;
}

/** 'YYYY-MM-DD HH:MM:SS' for "today +$days days" at $time ('HH:MM'). */
function dayAt(int $days, string $time): string
{
    // "today +-2 days" would be read as +2: a negative number carries its own sign.
    return date('Y-m-d', strtotime(sprintf('today %s%d days', $days < 0 ? '-' : '+', abs($days)))) . " {$time}:00";
}

/**
 * Book the given pitches as reservations (`prenotazioni`), each locked on its pitch with the length that fits it exactly, so the
 * engine keeps them where they are and the scenario does not depend on how it would place them. Codes are "<prefix><pitch>".
 */
function bookPitches(PDO $pdo, string $prefix, array $pitches, string $arrival, string $departure): void
{
    require_once dirname(__DIR__) . '/app/includes/pitch_inventory.php';
    $inventory = pitchInventory();
    $insert = $pdo->prepare(
        "INSERT INTO prenotazioni (`Registration Code`, Name, Lunghezza, Corrente, Piazzola,
                                   `Arrival DateTime`, `Departure DateTime`, `Timestamp`, Active, `Pitch Locked`)
         VALUES (?, ?, ?, '4', ?, ?, ?, CURDATE(), 'Y', 'Y')"
    );
    foreach ($pitches as $pitch) {
        $code = sprintf('%s%02d', $prefix, $pitch);
        $insert->execute([$code, "Booked {$code}", declaredLengthFor($inventory[$pitch]), $pitch, $arrival, $departure]);
    }
}

/**
 * Fill the campsite: a guest in `registrati` on every pitch 1-44, arrived two days ago at 14:00.
 * $leaving = [pitch => 'HH:MM'] leave TOMORROW at that time; everybody else leaves on day 3 at 07:30,
 * before any reception opens, so day 3 shows no arrival hours. Codes are "<prefix><pitch>".
 */
function fillCampsite(PDO $pdo, string $prefix, array $leaving): void
{
    require_once dirname(__DIR__) . '/app/includes/pitch_inventory.php';
    require_once dirname(__DIR__) . '/app/includes/pitch_rules.php';
    require_once __DIR__ . '/own_pitches.php';
    $arrived = date('Y-m-d', strtotime('today -2 days')) . ' 14:00:00';
    foreach (pitchInventory() as $pitch => $info) {
        if (in_array($pitch, DEV_OWN_PITCHES, true)) {
            continue;   // 45-49 are the manager's own
        }
        $declared = declaredLengthFor($info);
        $leaves = isset($leaving[$pitch])
            ? date('Y-m-d', strtotime('today +1 day')) . ' ' . $leaving[$pitch] . ':00'
            : date('Y-m-d', strtotime('today +3 days')) . ' 07:30:00';
        addGuestBetween($pdo, sprintf('%s%02d', $prefix, $pitch), $declared, $pitch, $arrived, $leaves);
    }
}

/** Tomorrow's leaving times of the "extend" scenarios. The first 14 pitches leave at 14:00, the next 15 at 16:00. */
const EXTEND_AT_1400 = [1, 2, 3, 14, 5, 9, 12, 13, 23, 4, 6, 8, 7, 11];
const EXTEND_AT_1600 = [15, 16, 17, 27, 19, 25, 31, 26, 35, 10, 21, 22, 24, 33, 37];

// 45-49 stay closed like in production: permanent freezes in the dev freeze file (the engine has no code rule for them).
require_once __DIR__ . '/own_pitches.php';
devEnsureOwnPitchFreezes(dirname($envPath) . '/gestionale_data');

switch ($scenario) {
    case 'basics':
        // Five unrelated reservations, all arriving tomorrow.
        addReservation($pdo, 'SC-A', 'Alpha',   5.4, 4, 1, 3);   // 5.5 m, 3 nights
        addReservation($pdo, 'SC-B', 'Bravo',   5.4, 4, 1, 1);   // 5.5 m, 1 night
        addReservation($pdo, 'SC-C', 'Charlie', 6.2, 10, 1, 2);  // 6.5 m, power
        addReservation($pdo, 'SC-D', 'Delta',   7.6, 4, 1, 2);   // 9 m class
        addReservation($pdo, 'SC-E', 'Echo',    8.0, 10, 1, 4);  // 9 m class, power, longest stay
        break;

    case 'group':
        // One booking of two vehicles (same name, same dates).
        addReservation($pdo, 'SC-G1', 'Rossi', 8.0, 4, 1, 2);
        addReservation($pdo, 'SC-G2', 'Rossi', 7.6, 4, 1, 2);
        break;

    case 'blocked':
        // A guest on site holds pitch 17 until the day after tomorrow (fixed: a guest
        // inside cannot move). SC-H was placed on pitch 30 by staff, but it is a
        // reservation, so the engine may move it.
        addGuestOnSite($pdo, 'SC-ON', 8.0, 17, -2, 4);           // on site, leaves in 2 days
        addReservation($pdo, 'SC-H', 'Human', 7.6, 4, 1, 2, 30);  // pre-placed on 30; movable
        addReservation($pdo, 'SC-N1', 'Early', 7.6, 4, 1, 2);     // overlaps both: needs another 9 m pitch
        addReservation($pdo, 'SC-N2', 'Late',  7.6, 4, 4, 2);     // arrives after the guest leaves
        break;

    case 'rearrange':
        // Step 1 of a pair: one short stay. Alone it takes the first-choice 5.5 m pitch (7).
        addReservation($pdo, 'SC-R1', 'Short', 5.4, 4, 1, 1);
        break;

    case 'rearrange-add':
        // Step 2: a LONGER stay arrives on the same dates. The next best pitch, 33, has the
        // same street rank as 7, so swapping would gain nothing: SC-R1 keeps pitch 7 and the
        // new one takes 33.
        addReservation($pdo, 'SC-R2', 'Long', 5.4, 4, 1, 3);
        break;

    case 'freed':
        // Step 1: guests on site hold both 6 m pitches (18, 20) for the next days, so a
        // 6 m vehicle (declared 5.8 m) tomorrow has to take a 6.5 m pitch: pitch 4.
        addGuestOnSite($pdo, 'SC-G18', 5.8, 18, -1, 6);
        addGuestOnSite($pdo, 'SC-G20', 5.8, 20, -1, 6);
        addReservation($pdo, 'SC-F1', 'Vehicle', 5.8, 4, 1, 2);
        break;

    case 'freed-release':
        // Step 2: both guests leave. The vehicle can now use its own class: moving to 18
        // is a better fit, so the engine moves it.
        $pdo->exec("DELETE FROM registrati WHERE `Registration Code` IN ('SC-G18', 'SC-G20')");
        break;

    case 'almost55':
        // Ten 5.4 m vehicles (the length is final: they fit the 5.5 m pitches), one night: tomorrow night. Six take the
        // 5.5 m pitches (7, 11, 24, 33, 37, 42), four spill onto the overflow pitches (18, 20, 4, 13,
        // 26, 39 are the six overflow pitches). Own level full, but 2 overflow pitches are free:
        // more than the reserve of 1, so nothing is blocked yet.
        for ($i = 1; $i <= 10; $i++) {
            addReservation($pdo, sprintf('SC-M%02d', $i), "Midsize {$i}", 5.4, 4, 1, 1);
        }
        break;

    case 'almost55-add':
        // The eleventh vehicle: only ONE overflow pitch stays free (the last one is kept back), so 5.0 to 5.4 m
        // are blocked for tomorrow night. 5.6 m and above stay open: the 6 m pitches are their own.
        addReservation($pdo, 'SC-M11', 'Midsize 11', 5.4, 4, 1, 1);
        break;

    case 'handover':
        // The manager's example, on dev dates: TODAY every pitch (1-44) holds a guest, so the engine blocks
        // today's date for everybody. TOMORROW the guests of 9 pitches leave at 16:15 (HANDOVER_LEAVING); the other 30 stay and leave on day 3 at 07:30, before any reception opens, so
        // that day 3 shows no window. Nobody is booked: only the departures matter here.
        // Expected from the engine: tomorrow, arrivals are accepted only from 16:15 to reception closing (every length).
        fillCampsite($pdo, 'SC-H', HANDOVER_LEAVING);
        break;

    case 'handover-earlier':
        // Second run: the seven guests (the ones that left at 16:15) announce 14:30 instead.
        // Every length now opens at 14:30: tomorrow's arrival hours move from 16:15 to 14:30.
        foreach (array_keys(HANDOVER_LEAVING) as $pitch) {
            $pdo->prepare("UPDATE registrati SET `Departure DateTime` = ? WHERE `Registration Code` = ?")
                ->execute([date('Y-m-d', strtotime('today +1 day')) . ' 14:30:00', sprintf('SC-H%02d', $pitch)]);
        }
        break;

    case 'extend':
        // Step 1. Tomorrow 14 guests leave at 14:00 and 15 more at 16:00; the other 15 stay on. With your own
        // range "tomorrow 14:00-19:15" in Blocco Date the engine leaves it alone: space is there from 14:00.
        // Without your range it writes "tomorrow arrivals from 14:00".
        fillCampsite($pdo, 'SC-X', array_fill_keys(EXTEND_AT_1400, '14:00') + array_fill_keys(EXTEND_AT_1600, '16:00'));
        break;

    case 'extend-add':
        // Step 2. The 14 guests who were leaving at 14:00 prolong by one night (now day after tomorrow, 14:00).
        // Only the 15 leaving at 16:00 are left free tomorrow, so space comes only from 16:00.
        // The engine then moves your 14:00 range forward: it deletes it and writes 16:00-19:15 in the automatic list.
        foreach (EXTEND_AT_1400 as $pitch) {
            $pdo->prepare("UPDATE registrati SET `Departure DateTime` = ? WHERE `Registration Code` = ?")
                ->execute([date('Y-m-d', strtotime('today +2 days')) . ' 14:00:00', sprintf('SC-X%02d', $pitch)]);
        }
        break;

    case 'sunday':
        // The manager's case: on Sunday pitches 17 and 30 (the two furthest 9 m pitches) must be empty from 08:30, when
        // reception opens, until 14:15. Nobody can leave before opening, so nobody can sleep there on Saturday night.
        // The freeze is weekly (Sunday, 08:30-14:15, from today until removed), stored where the map page stores it.
        $saturday = date('Y-m-d', strtotime('next saturday'));
        $sunday   = date('Y-m-d', strtotime("{$saturday} +1 day"));
        $freezeDir = dirname($envPath) . '/gestionale_data';
        is_dir($freezeDir) || mkdir($freezeDir, 0775, true);
        $entries = [];
        foreach ([17, 30] as $i => $pitch) {
            $entries[] = ['id' => sprintf('5c%010x', $i + 1), 'pitch' => $pitch, 'from' => date('Y-m-d'), 'to' => null,
                          'note' => 'scenario sunday', 'created' => date('Y-m-d H:i:s'),
                          'repeat' => ['days' => [7], 'start' => '08:30', 'end' => '14:15']];
        }
        file_put_contents($freezeDir . '/pitch_freezes.json', json_encode(['frozen' => $entries], JSON_PRETTY_PRINT) . "\n");
        devEnsureOwnPitchFreezes($freezeDir);   // the file was just replaced: put the permanent freezes of 45-49 back

        $add = function (string $code, string $name, string $arrival, string $departure, ?int $pitch) use ($pdo): void {
            $pdo->prepare(
                "INSERT INTO prenotazioni (`Registration Code`, Name, Lunghezza, Corrente, Piazzola,
                                           `Arrival DateTime`, `Departure DateTime`, `Timestamp`, Active)
                 VALUES (?, ?, 8.0, '4', ?, ?, ?, CURDATE(), 'Y')"
            )->execute([$code, $name, $pitch, $arrival, $departure]);
        };
        // All three are 8.0 m, so only the 9 m pitches fit. Without the freeze the furthest ones, 17 then 30, win.
        $add('SC-SU1', 'Saturday night', "{$saturday} 15:00:00", "{$sunday} 10:00:00", 17);   // placed by hand on a pitch closed Sunday morning
        $add('SC-SU2', 'Sunday 13:00',   "{$sunday} 13:00:00", date('Y-m-d', strtotime("{$sunday} +2 days")) . ' 10:00:00', null);
        $add('SC-SU3', 'Sunday 14:30',   "{$sunday} 14:30:00", date('Y-m-d', strtotime("{$sunday} +2 days")) . ' 10:00:00', null);
        // Expected, worked out by hand (the longest stays go first; 17 and 30 are rank 0, then pitch 3):
        //   SC-SU3 arrives 14:30, after the window: takes 17.
        //   SC-SU2 arrives 13:00, inside the window of 17 and 30; 17 is taken anyway: takes 3.
        //   SC-SU1 sleeps Saturday night and leaves Sunday 10:00, inside the window: it is MOVED off 17. 3 is free
        //          until SC-SU2 arrives at 13:00, so it takes 3.
        // Availability: with every other pitch free nothing is blocked; to see Saturday blocked close more pitches.
        echo "Freeze written: pitches 17 and 30, every Sunday 08:30-14:15. Saturday is {$saturday}, Sunday {$sunday}.\n";
        break;

    case 'street':
        // Columns A (1-3) and E (27-30) of the 9 m pitches are closed by guests on site (8.5 m, for the whole period), so
        // only column C (14, 15, 16, 17; 14 closest to the street, 17 furthest) is open.
        foreach ([1, 2, 3, 27, 28, 29, 30] as $pitch) {
            addGuestOnSite($pdo, sprintf('SC-G%02d', $pitch), 8.5, $pitch, -1, 8);
        }
        // Two friends (same name and dates = one group), 7.6 m each, placed by hand on 17 and 16, 5 nights from tomorrow.
        addReservation($pdo, 'SC-ST1', 'Rossi family', 7.6, 4, 1, 5, 17);
        addReservation($pdo, 'SC-ST2', 'Rossi family', 7.6, 4, 1, 5, 16);
        // A 9.0 m camper (the manager puts the length by hand), 3 nights from tomorrow: no pitch yet.
        addReservation($pdo, 'SC-ST3', 'Big camper', 9.0, 4, 1, 3, null);
        // Expected, worked out by hand:
        //   SC-ST3 (9.0 m) must be further than both friends: it takes 17, the furthest pitch of the column.
        //   The friends stay side by side (one group) on 15 and 16: the one that was on 17 moves to 15, the other keeps 16.
        //   Street order: 0 inversions. Without the rule the camper would get 15, nearer than both friends.
        break;

    case 'locked':
        // Staff placed a 5.5 m van on 17, a 9 m pitch the engine keeps for long vehicles, and ticked "Non spostare da questa piazzola".
        addReservation($pdo, 'SC-LK1', 'Locked van', 5.5, 4, 1, 4, 17, true);
        // Same van, same pitch class, NOT locked: the control case.
        addReservation($pdo, 'SC-LK2', 'Free van', 5.5, 4, 1, 4, 16);
        // An 8.0 m camper for the same nights, no pitch yet: only the 9 m pitches fit it.
        addReservation($pdo, 'SC-LK3', 'Camper', 8.0, 4, 1, 4);
        // A lock without a pitch (the forms never save this; a row written elsewhere could).
        addReservation($pdo, 'SC-LK4', 'Lock no pitch', 6.0, 4, 1, 2, null, true);
        // Expected, worked out by hand:
        //   SC-LK1 stays on 17: listed under "will not touch" as "locked by staff", with the warning
        //          "reserved for 7.5 m and above" (the lock was a deliberate exception, the report says so).
        //   SC-LK2 leaves 16 for a pitch of its own class (5.5 m counts as 6.0 m, so a 6.0 m pitch such as 18).
        //   SC-LK3 cannot have 17 (locked): it takes 30, the next furthest 9 m pitch.
        //   SC-LK4 gets a pitch like any reservation, plus the warning "locked but has no pitch, the lock is ignored".
        break;

    case 'limits':
        // The manager's case, on dev dates. "Tomorrow" is the 4th, "the day after tomorrow" the 5th. Nobody is on site. The eleven 9 m pitches
        // (1 2 3 14 15 16 17 27 28 29 30) each get a guest arriving the day after tomorrow at 15:30 for two nights, leaving at 19:30 on day 4
        // (after reception closes, so the 9 m pitches are not empty at any moment of the day). Reception 09:15-19:15 (dev/.root config2.json).
        // Expected, worked out by hand (README, "Departure limits"):
        //   - the 9 m class has no pitch left for the nights of day 2 and 3 -> 7.6 7.8 8.0 m: ONE night entry, 19:16-23:59, day 2 -> day 3;
        //   - 7.2 and 7.4 m are untouched: their own pitches (7.5 m) are all free, whatever the 9 m pitches do;
        //   - departure limits: on day 2, 7.6 7.8 8.0 m must leave by 14:30 (15:30 minus one hour); no other length has one;
        //   - on day 4 the 9 m guests leave at 19:30, after reception closes (19:15): no 9 m pitch is empty while reception is open, so 7.6 7.8 8.0 m are
        //     blocked ALL DAY on day 4 (an ordinary whole-day entry, no times; the other classes are open from the start).
        // In the form: a 7.8 m guest arriving tomorrow up to 14:30 and leaving on day 2 is accepted; at 14:45 or 17:00 refused; sleeping the
        // nights of day 2 or 3 refused. Try it with: php dev/add_reservations.php dev/.root/db.env --day=1 --time=14:30 --like-form 7.8:4:1
        require_once dirname(__DIR__) . '/app/includes/pitch_inventory.php';
        require_once dirname(__DIR__) . '/app/includes/pitch_availability.php';
        $nine = array_keys(array_filter(pitchInventory(), fn (array $p): bool => $p['length'] === 90));
        bookPitches($pdo, 'SC-LM', $nine, dayAt(2, '15:30'), dayAt(4, '19:30'));

        // The 6 m class on day 4 (5.6, 5.8 and 6.0 m are ONE bucket: the rule cannot tell 6.0 m from 5.8 m). Its own pitches (18, 20) and the pitches it
        // may overflow onto (4 6 8 13 21 22 26 32 34 39) all get a guest the day after tomorrow at 15:30. The overflow pitches stay taken until day 5 at
        // 11:00; the two own pitches leave on day 4 at 18:00. The lists come from availabilityBuckets(), not from this comment.
        // Expected, worked out by hand:
        //   - nights of day 2 and 3: no own pitch and no overflow pitch free -> 5.6 5.8 6.0 m blocked: night entry 19:16-23:59, day 2 -> day 3
        //     (the same entry as the 9 m class, one line per length);
        //   - night of day 4: the two own pitches are free (their guests leave that day), nothing above is -> not blocked (two own pitches left,
        //     only the LAST own pitch is kept back);
        //   - day 4, moment by moment: before 18:00 no own pitch is empty and no overflow pitch either -> blocked; at 18:00 two own pitches are empty
        //     -> open. So a timed block 09:15-18:00 on day 4 for 5.6 5.8 6.0 m only: arrival from 18:00 to 19:15;
        //   - departure limit: night 1 is free for the whole class and every pitch of it gets a guest on day 2 at 15:30 -> on day 2 the class must
        //     leave by 14:30, like the 9 m class (3 more entries);
        //   - the other classes keep their own pitches (5.0-5.4 m: seven 5.5 m pitches free; 6.2-6.8 m and 7.0 m: pitches 10 23 35 36 free), so open.
        $bucket6 = array_values(array_filter(availabilityBuckets(), fn (array $b): bool => in_array('6.0', $b['lengths'], true)))[0];
        bookPitches($pdo, 'SC-L6', $bucket6['overflow'], dayAt(2, '15:30'), dayAt(5, '11:00'));
        bookPitches($pdo, 'SC-L6', $bucket6['own'], dayAt(2, '15:30'), dayAt(4, '18:00'));
        break;

    case 'double':
        // Day 1 = "the 1st", day 2 = "the 2nd", day 3 = "the 3rd" (dates relative to today). Reception 09:15-19:15.
        //   9 m class: a guest on site on each of the eleven 9 m pitches (arrived two days ago), leaving on day 3 at 11:00 -> the nights of today, day 1 and
        //     day 2 have no 9 m pitch.
        //   6 m class (5.6 5.8 6.0 m, ONE bucket; its own pitches and the pitches it overflows onto): a reservation on each pitch from day 2 at 15:30
        //     to day 3 at 11:00 -> the night of day 1 is free for the class, the night of day 2 is not, and every pitch is needed again on day 2 at 15:30.
        // Expected, worked out by hand:
        //   - 7.6 7.8 8.0 m: night entry (19:16-23:59) from today to day 2, so nobody of these lengths can arrive on the 1st or on the 2nd; on day 3 the
        //     pitches empty at 11:00: a timed block 09:15-11:00;
        //   - 5.6 5.8 6.0 m: night entry (19:16-23:59) on day 2 only (the night of day 1 is open), a timed block 09:15-11:00 on day 3 (its own pitches
        //     leave at 11:00), and a DEPARTURE LIMIT on day 2: 14:30 (15:30 minus one hour). So a 6 m vehicle arrives on the 1st up to 14:30 and leaves on
        //     the 2nd (the departure time follows the arrival time); arriving later or sleeping the 2nd is refused;
        //   - the other lengths are untouched (their own pitches are free).
        // A booking of two vehicles is refused as a whole when ONE of them is refused: two 6.0 m vehicles on the 1st at 11:00 -> the 2nd are accepted;
        // 6.0 + 7.8 m are refused (7.8 m); 6.0 + 6.0 m at 14:45 are refused by the limit.
        require_once dirname(__DIR__) . '/app/includes/pitch_inventory.php';
        require_once dirname(__DIR__) . '/app/includes/pitch_availability.php';
        $inventory = pitchInventory();
        foreach (array_keys(array_filter($inventory, fn (array $p): bool => $p['length'] === 90)) as $pitch) {
            addGuestBetween($pdo, sprintf('SC-D9%02d', $pitch), declaredLengthFor($inventory[$pitch]), $pitch, dayAt(-2, '14:00'), dayAt(3, '11:00'));
        }
        $bucket6 = array_values(array_filter(availabilityBuckets(), fn (array $b): bool => in_array('6.0', $b['lengths'], true)))[0];
        bookPitches($pdo, 'SC-D6', array_merge($bucket6['own'], $bucket6['overflow']), dayAt(2, '15:30'), dayAt(3, '11:00'));
        break;

    case 'lastpitch':
        // Every pitch holds a guest (arrived two days ago). Tomorrow at 11:00 the guests of ONE 7.5 m pitch (25) and TWO 5.5 m pitches (7, 11)
        // leave; everybody else stays until day 3 at 07:30. No 9 m pitch is ever free.
        // Expected, worked out by hand (README, "Second condition"):
        //   - 5.0-5.4 m: two own pitches empty, nothing above -> open (only the LAST own pitch is kept back); arrivals only from 11:00 (when
        //     they empty): tomorrow's arrival range 11:00-19:15;
        //   - 7.2-7.4 m: ONE own pitch (25) empty, no 9 m pitch free -> BLOCKED for tomorrow night and the next, although a 7.5 m pitch is
        //     empty (before 29/11/2026 they stayed open);
        //   - every other length is blocked as well: its own pitches are all taken and nothing (or one pitch) above is free;
        //   - today every pitch is taken: today is a full date.
        fillCampsite($pdo, 'SC-LP', [25 => '11:00', 7 => '11:00', 11 => '11:00']);
        break;

    case 'fullday':
        // Everything is booked (locked, one reservation per pitch 1-44) from the day after tomorrow at 13:30 for two nights, leaving at 13:30 on day 4.
        // Nobody is on site, so tomorrow night is free for every length.
        // Expected, worked out by hand:
        //   - the nights of day 2 and 3 are full for every length: both are full DATES (arrivalDisabledDates), not length entries;
        //   - the form lets a guest LEAVE on a full date, so every length has a departure limit on day 2: 12:30 (13:30 minus one hour);
        //   - on day 4 every pitch empties at 13:30: arrivals are accepted only from 13:30 to 19:15, the same for every length.
        // In the form: arriving tomorrow at 11:00 for one night is accepted, at 13:00 refused; arriving on day 2 refused; on day 4 only from 13:30.
        require_once dirname(__DIR__) . '/app/includes/pitch_inventory.php';
        require_once __DIR__ . '/own_pitches.php';
        $all = array_values(array_diff(array_keys(pitchInventory()), DEV_OWN_PITCHES));
        bookPitches($pdo, 'SC-FD', $all, dayAt(2, '13:30'), dayAt(4, '13:30'));
        break;

    case 'overload':
        // Twelve 7.6 m vehicles want the eleven 9 m pitches on the same nights.
        for ($i = 1; $i <= 12; $i++) {
            addReservation($pdo, sprintf('SC-O%02d', $i), "Overload {$i}", 7.6, 4, 1, 2);
        }
        break;
}

echo "Scenario '{$scenario}' loaded.\n";
