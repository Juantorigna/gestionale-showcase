<?php
declare(strict_types=1);

// ============================================================
//  scenario_demo.php — Hand-made scenarios WITHOUT a database
//
//  Usage (from the repository root, any OS with PHP 8):
//      php tests/scenario_demo.php            run all scenarios
//      php tests/scenario_demo.php basics     run one
//      scenarios: basics | group | blocked | overload | rearrange | freed
//
//  The same situations as dev/scenario.php, but built in memory and fed
//  straight to the allocator. What it skips: reading and classifying rows from
//  MySQL (pitch_engine.php, engineLoad). What it checks: ordering, eligibility,
//  scoring, groups, fixed stays, ejection.
//
//  Each reservation shows the pitch the engine chose next to the pitch worked
//  out by hand from docs/auto_piazzola_rules.md. Exit code 0 = all match.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_allocator.php';

date_default_timezone_set('Europe/Rome');

/** Arrival at 14:00 and departure at 10:00, counted in days from today. */
function stay(int $arrDay, int $nights): array
{
    $today = new DateTimeImmutable('today');
    return [
        $today->modify("+{$arrDay} days")->format('Y-m-d') . ' 14:00:00',
        $today->modify('+' . ($arrDay + $nights) . ' days')->format('Y-m-d') . ' 10:00:00',
    ];
}

/**
 * One reservation as the engine would load it. $expected is the hand-derived pitch
 * (null = no pitch).
 */
function reservation(int $id, string $code, string $name, float $length, int $amps, int $arrDay, int $nights, ?int $expected): array
{
    [$arrival, $departure] = stay($arrDay, $nights);
    return [
        'id' => $id, 'code' => $code, 'name' => $name, 'length' => $length, 'amps' => $amps, 'nights' => $nights,
        'expected'  => $expected,
        'group'     => $name . '|' . $arrival . '|' . $departure,
        'arrival'   => $arrival,
        'departure' => $departure,
        'booked'    => date('Y-m-d'),
        'effective' => effectiveLengthTenths($length),
        'power'     => isPowerVehicle($amps),
    ];
}

/** @return array{0: array[], 1: array[], 2: string} reservations, fixed stays, description */
function scenario(string $name): array
{
    $fixed = [];
    switch ($name) {
        case 'basics':
            $r = [
                reservation(1, 'SC-A', 'Alpha',   5.4, 4, 1, 3, 7),
                reservation(2, 'SC-B', 'Bravo',   5.4, 4, 1, 1, 33),
                reservation(3, 'SC-C', 'Charlie', 6.2, 10, 1, 2, 4),
                reservation(4, 'SC-D', 'Delta',   7.6, 4, 1, 2, 30),
                reservation(5, 'SC-E', 'Echo',    8.0, 10, 1, 4, 17),
            ];
            return [$r, $fixed, 'Five unrelated reservations arriving tomorrow'];

        case 'group':
            $r = [
                reservation(1, 'SC-G1', 'Rossi', 8.0, 4, 1, 2, 17),
                reservation(2, 'SC-G2', 'Rossi', 7.6, 4, 1, 2, 16),
            ];
            return [$r, $fixed, 'One booking of two vehicles: same name, same dates'];

        case 'blocked':
            // Guest on site on pitch 17 until the day after tomorrow: the only fixed stay.
            // SC-H was pre-placed on 30 by staff, but reservations are movable.
            [$a, $d] = stay(-2, 4);
            $fixed[] = ['pitch' => 17, 'arrival' => $a, 'departure' => $d, 'power' => false];
            $r = [
                reservation(1, 'SC-N1', 'Early', 7.6, 4, 1, 2, 30),
                reservation(2, 'SC-N2', 'Late',  7.6, 4, 4, 2, 17),
                reservation(3, 'SC-H',  'Human', 7.6, 4, 1, 2, 3),
            ];
            return [$r, $fixed, 'Pitch 17 held by a guest on site; a reservation pre-placed on 30 is moved'];

        case 'overload':
            $expected = [10 => 17, 11 => 30, 12 => 3, 1 => 16, 2 => 29, 3 => 2, 4 => 15, 5 => 28, 6 => 1, 7 => 14, 8 => 27, 9 => null];
            $r = [];
            for ($i = 1; $i <= 12; $i++) {
                $r[] = reservation($i, sprintf('SC-O%02d', $i), "Overload {$i}", 7.6, 4, 1, 2, $expected[$i]);
            }
            return [$r, $fixed, 'Twelve 7.6 m vehicles for the eleven 9 m pitches'];
    }

    return [[], [], ''];
}

/**
 * Multi-pass scenarios simulate several engine runs one after the other. After each pass
 * the pitches chosen are carried into the next pass as `current` (what the database holds),
 * exactly as happens between two real runs.
 *
 *   rearrange: A short stay holds pitch 7. A longer stay arrives on the same dates.
 *              Longer stays prefer the far pitches, but the next best one (33) has the same
 *              street rank as 7, so a swap gains nothing and the first one stays.
 *   freed:     BETTER FIT. A 6 m vehicle has to sit on a 6.5 m pitch because both 6 m
 *              pitches (18, 20) are held by guests on site. The guests leave: now the
 *              vehicle fits its own class, which is a better fit, so it moves to 18.
 *
 * @return array[] list of [description, reservations, fixed stays]
 */
function multiPass(string $name): array
{
    if ($name === 'rearrange') {
        return [
            ['Pass 1: only a short stay (1 night)', [
                reservation(1, 'SC-R1', 'Short', 5.4, 4, 1, 1, 7),
            ], []],
            ['Pass 2: a longer stay (3 nights) arrives on the same dates; the first one stays', [
                reservation(1, 'SC-R1', 'Short', 5.4, 4, 1, 1, 7),
                reservation(2, 'SC-R2', 'Long',  5.4, 4, 1, 3, 33),
            ], []],
        ];
    }

    // 'freed'
    $guests = [];
    foreach ([18, 20] as $p) {
        [$a, $d] = stay(-1, 6);
        $guests[] = ['pitch' => $p, 'arrival' => $a, 'departure' => $d, 'power' => false];
    }
    return [
        ['Pass 1: guests on site hold both 6 m pitches', [
            reservation(1, 'SC-F1', 'Vehicle', 5.8, 4, 1, 2, 4),
        ], $guests],
        ['Pass 2: the guests have left; the vehicle moves into its own class', [
            reservation(1, 'SC-F1', 'Vehicle', 5.8, 4, 1, 2, 18),
        ], []],
    ];
}

$wanted = $argv[1] ?? 'all';
$names  = $wanted === 'all' ? ['basics', 'group', 'blocked', 'overload', 'rearrange', 'freed'] : [$wanted];
$failures = 0;

foreach ($names as $name) {
    if ($name === 'rearrange' || $name === 'freed') {
        $carried = [];   // id => pitch chosen in the previous pass
        foreach (multiPass($name) as [$passDescription, $reservations, $fixed]) {
            foreach ($reservations as $k => $r) {
                $reservations[$k]['current'] = $carried[$r['id']] ?? null;
            }
            $decisions = (new PitchAllocator($fixed))->allocate($reservations);
            echo "== {$name}. {$passDescription}\n";
            printf("%-8s %-12s %5s %4s %3s  %-8s %-9s %-9s %s\n", 'code', 'name', 'len', 'A', 'n', 'before', 'engine', 'by hand', '');
            foreach ($reservations as $r) {
                $got = $decisions[$r['id']]['pitch'];
                $ok  = ($got === $r['expected']);
                $failures += $ok ? 0 : 1;
                printf("%-8s %-12s %5.1f %4d %3d  %-8s %-9s %-9s %s\n", $r['code'], $r['name'], $r['length'], $r['amps'],
                    $r['nights'], $r['current'] ?? '-', $got ?? 'none', $r['expected'] ?? 'none', $ok ? 'PASS' : 'FAIL');
                $carried[$r['id']] = $got;
            }
            echo PHP_EOL;
        }
        continue;
    }

    [$reservations, $fixed, $description] = scenario($name);
    if ($reservations === []) {
        fwrite(STDERR, "Unknown scenario '{$name}'. Use: basics | group | blocked | overload | all\n");
        exit(2);
    }

    $decisions = (new PitchAllocator($fixed))->allocate($reservations);

    echo "== {$name}: {$description}\n";
    printf("%-8s %-12s %5s %4s %3s  %-9s %-9s %s\n", 'code', 'name', 'len', 'A', 'n', 'engine', 'by hand', '');
    foreach ($reservations as $r) {
        $got = $decisions[$r['id']]['pitch'];
        $ok  = ($got === $r['expected']);
        $failures += $ok ? 0 : 1;
        printf("%-8s %-12s %5.1f %4d %3d  %-9s %-9s %s\n",
            $r['code'], $r['name'], $r['length'], $r['amps'], $r['nights'],
            $got ?? 'none', $r['expected'] ?? 'none', $ok ? 'PASS' : 'FAIL');
    }
    echo PHP_EOL;
}

echo $failures === 0 ? "All scenarios match.\n" : "{$failures} reservation(s) differ from the hand-derived answer.\n";
exit($failures === 0 ? 0 : 1);
