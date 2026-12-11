<?php
declare(strict_types=1);

// ============================================================
//  street_order_test.php — On the 9 m pitches the longer vehicle sits further from the street
//
//  Run from the repository root (no database needed):
//      php tests/street_order_test.php
//
//  The manager's rule, above every other criterion: on pitches 1-3, 14-17 and 27-30 the longer the vehicle,
//  the further from the street. Row 0 is the street side of a column: 1, 14 and 27 are the closest; 3, 17
//  and 30 the furthest. It is counted per column, between vehicles on site at the same time; equal lengths have
//  no preference. Nobody loses a pitch because of it (best effort).
//
//  Each expected value below was worked out by hand (the reasoning is written next to it).
//  Dates are day offsets from 2030-01-01. Lengths are tenths of a metre: 76 = 7.6 m, 90 = 9.0 m.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_allocator.php';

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

/** A movable reservation: arrives $arrDay at 14:00 and stays $nights nights. */
function res(int $id, string $group, int $arrDay, int $nights, int $effective, ?int $current = null): array
{
    $base = new DateTimeImmutable('2030-01-01');

    return [
        'id' => $id, 'group' => $group, 'booked' => '2029-12-01', 'effective' => $effective, 'power' => false, 'current' => $current,
        'arrival'   => $base->modify("+{$arrDay} days")->format('Y-m-d') . ' 14:00:00',
        'departure' => $base->modify('+' . ($arrDay + $nights) . ' days')->format('Y-m-d') . ' 10:00:00',
    ];
}

/** A stay that never moves (a guest on site, or a pitch out of use), from day $from to day $to, optionally with its vehicle length. */
function fixed(int $pitch, int $from, int $to, ?int $effective = null): array
{
    $base = new DateTimeImmutable('2030-01-01');

    return ['pitch' => $pitch, 'power' => false, 'effective' => $effective,
        'arrival'   => $base->modify("{$from} days")->format('Y-m-d') . ' 00:00:00',
        'departure' => $base->modify("{$to} days")->format('Y-m-d') . ' 00:00:00'];
}

/** Take these pitches out of use for the whole test period. */
function closed(array $pitches): array
{
    return array_map(fn (int $p): array => fixed($p, -30, 60), $pitches);
}

/** @return array{0: array<int, ?int>, 1: int} pitch per reservation id, and the street-order inversions left */
function run(array $fixedStays, array $reservations): array
{
    $allocator = new PitchAllocator($fixedStays);
    $out = [];
    foreach ($allocator->allocate($reservations) as $id => $d) {
        $out[$id] = $d['pitch'];
    }

    return [$out, $allocator->streetInversions()];
}

const COLUMN_A = [1, 2, 3];
const COLUMN_C = [14, 15, 16, 17];
const COLUMN_E = [27, 28, 29, 30];
const ONLY_COLUMN_C = [1, 2, 3, 27, 28, 29, 30];   // closes the other two columns of 9 m pitches

// ── 1. The longer vehicle ends up further from the street ──
// Only column C is open. 7.6 m stays 5 nights, 8.0 m stays 2: the longer STAY is placed first and takes 17, the furthest.
// Then the 8.0 m vehicle would get 16, nearer than the shorter 7.6 m one: an inversion. The two swap: 8.0 m -> 17, 7.6 m -> 16.
[$p, $inv] = run(closed(ONLY_COLUMN_C), [res(1, 'a', 0, 5, 76), res(2, 'b', 0, 2, 80)]);
check('7.6 m (long stay) and 8.0 m (short stay) in one column: the 8.0 m one is further', $p, [1 => 16, 2 => 17]);
check('...no inversion left', $inv, 0);

// ── 2. Equal lengths have no preference: friends stay together ──
// All 9 m pitches free. Two 7.6 m vehicles of one group: the second goes next to the first (16 next to 17), not to
// the other column's far end (30), because nothing about their lengths calls for a different order.
[$p, $inv] = run([], [res(1, 'friends', 0, 3, 76), res(2, 'friends', 0, 3, 76)]);
check('two equal 7.6 m vehicles of one group: side by side (17 and 16)', $p, [1 => 17, 2 => 16]);
check('...no inversion (equal lengths)', $inv, 0);

// ── 3. The manager's example: friends parked together, then a 9.0 m vehicle arrives ──
// Only column C open. Friends (two 7.6 m, 5 nights) take 17 and 16. A 9.0 m vehicle (3 nights) can only get 15 or 14,
// nearer than both friends. The 9.0 m vehicle takes 17 and the friend who was there moves to 15: the friends stay next to
// each other (15 and 16) and the longest vehicle is the furthest.
[$p, $inv] = run(closed(ONLY_COLUMN_C), [res(1, 'friends', 0, 5, 76), res(2, 'friends', 0, 5, 76), res(3, 'solo', 0, 3, 90)]);
check('friends 7.6 m + a 9.0 m vehicle: the 9.0 m takes 17', $p[3], 17);
$friends = [$p[1], $p[2]];
sort($friends);
check('...and the friends stay together, side by side at 15 and 16', $friends, [15, 16]);
check('...no inversion', $inv, 0);

// ── 4. Columns are independent ──
// All 9 m pitches free: 7.6 m takes 17. The 8.0 m vehicle could take 16 (nearer than the 7.6 m: inversion) or 30 (another
// column, equally far, no inversion). It takes 30.
[$p, $inv] = run([], [res(1, 'a', 0, 5, 76), res(2, 'b', 0, 2, 80)]);
check('another column is free: the longer vehicle takes its far end (30) instead of displacing anybody', $p, [1 => 17, 2 => 30]);
check('...no inversion', $inv, 0);

// ── 5. Only vehicles on site together are compared ──
// Only column C open. 7.6 m on days 0-2, 8.0 m on days 5-7: never on site together, both can use the furthest pitch.
[$p, $inv] = run(closed(ONLY_COLUMN_C), [res(1, 'a', 0, 2, 76), res(2, 'b', 5, 2, 80)]);
check('stays that do not overlap: both take 17', $p, [1 => 17, 2 => 17]);
[$p, $inv] = run(closed(ONLY_COLUMN_C), [res(1, 'a', 0, 3, 76), res(2, 'b', 2, 3, 80)]);   // overlap on one night (day 2 to 3)
check('overlapping by one night counts: the 8.0 m one is further', $p, [1 => 16, 2 => 17]);

// ── 6. Best effort: nobody loses a pitch for the sake of the order ──
// Only 16 and 17 are open. The 7.6 m vehicle (7 nights) takes 17; the 8.0 m one (2 nights) gets 16: an inversion.
// A swap would put the 7.6 m vehicle on 16, but 16 is out of use on days 4-6, inside its stay: impossible.
// So the inversion stays, both vehicles keep a valid pitch, and it is counted.
[$p, $inv] = run(array_merge(closed(array_merge(ONLY_COLUMN_C, [14, 15])), [fixed(16, 4, 6)]), [res(1, 'a', 0, 7, 76), res(2, 'b', 0, 2, 80)]);
check('swap impossible: both still have a pitch (7.6 m on 17, 8.0 m on 16)', $p, [1 => 17, 2 => 16]);
check('...and the inversion is reported', $inv, 1);

// ── 7. Guests already on site take part when their length is known ──
// A 7.6 m guest sits on 17 days -2 to 3. Columns A and E are closed. A 9.0 m vehicle arrives (days 0-2): 14, 15 and 16
// are all nearer than the guest, nothing can be done. It takes the best of them (16) and the inversion is counted.
$onSite = array_merge(closed(array_merge(COLUMN_A, COLUMN_E)), [fixed(17, -2, 3, 76)]);
[$p, $inv] = run($onSite, [res(1, 'solo', 0, 2, 90)]);
check('guest on site on 17: the 9.0 m vehicle takes 16', $p, [1 => 16]);
check('...one inversion, caused by the guest, reported', $inv, 1);
// With column E open the same vehicle goes to 30, further than any 7.6 m guest in its column: no inversion.
[$p, $inv] = run(array_merge(closed(COLUMN_A), [fixed(17, -2, 3, 76)]), [res(1, 'solo', 0, 2, 90)]);
check('column E open: it takes 30', [$p, $inv], [[1 => 30], 0]);
// A guest whose length is unknown (storage, frozen window) is ignored by the rule.
[$p, $inv] = run(array_merge(closed(array_merge(COLUMN_A, COLUMN_E)), [fixed(17, -2, 3, null)]), [res(1, 'solo', 0, 2, 90)]);
check('guest with no known length: no inversion counted', $inv, 0);

// ── 8. A reservation that already sits wrongly is moved (the order outranks stability) ──
// Both hold a pitch already ("settled"), the 8.0 m one nearer than the 7.6 m one. The order beats stability.
[$p, $inv] = run(closed(ONLY_COLUMN_C), [res(1, 'a', 0, 3, 76, 17), res(2, 'b', 0, 3, 80, 16)]);
check('settled reservations in the wrong order are swapped', [$p, $inv], [[1 => 16, 2 => 17], 0]);
// Already in the right order: nobody moves.
[$p, $inv] = run(closed(ONLY_COLUMN_C), [res(1, 'a', 0, 3, 76, 16), res(2, 'b', 0, 3, 80, 17)]);
check('settled in the right order: nobody moves', [$p, $inv], [[1 => 16, 2 => 17], 0]);

// ── 9. The rule applies only to the 9 m pitches ──
// A 7.5 m vehicle (effective 75) prefers its own 7.5 m class (0 levels up) to a 9 m pitch: pitch 5 (the first one that fits).
[$p, $inv] = run([], [res(1, 'a', 0, 3, 75), res(2, 'b', 0, 3, 90)]);
check('7.5 m vehicle stays on a 7.5 m pitch; 9.0 m takes 17', $p, [1 => 5, 2 => 17]);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
