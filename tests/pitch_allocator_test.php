<?php
declare(strict_types=1);

// ============================================================
//  pitch_allocator_test.php — Command-line tests for
//  pitch_scoring.php and pitch_allocator.php
//
//  Run from the repository root:
//      php tests/pitch_allocator_test.php
//
//  Expected values were derived by hand from docs/auto_piazzola_rules.md
//  (the arithmetic is written next to each test), not copied from output.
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

/** Build one movable reservation. Dates are day offsets from 2030-01-01. */
function res(int $id, string $group, int $arrDay, int $nights, int $effective, bool $power = false, string $booked = '2029-12-01'): array
{
    $base = new DateTimeImmutable('2030-01-01');
    return [
        'id'        => $id,
        'group'     => $group,
        'arrival'   => $base->modify("+{$arrDay} days")->format('Y-m-d') . ' 14:00:00',
        'departure' => $base->modify('+' . ($arrDay + $nights) . ' days')->format('Y-m-d') . ' 10:00:00',
        'booked'    => $booked,
        'effective' => $effective,
        'power'     => $power,
    ];
}

/** Pitch chosen for each id, as [id => pitch]. */
function pitches(array $decisions): array
{
    $out = [];
    foreach ($decisions as $id => $d) {
        $out[$id] = $d['pitch'];
    }
    return $out;
}

// ── Helpers ──
check('nights across a month end', stayNights('2030-01-30 14:00:00', '2030-02-02 10:00:00'), 3);
check('same-day stay has 0 nights', stayNights('2030-01-30 08:00:00', '2030-01-30 18:00:00'), 0);
check('distance to itself', pitchDistance(19, 19), 0);
check('distance 17-19 (facing)', pitchDistance(17, 19), 1);
check('distance 16-19', pitchDistance(16, 19), 2);

// ── Scoring order ──
check('score ranks the lower street rank first',
    compareScores(
        pitchScore(76, false, 17, [], false),   // bottom of column C: rank 0
        pitchScore(76, false, 16, [], false)    // one above: rank 1
    ) < 0, true);

// ── Allocation: street distance and stay length ──
// A 7.6 m vehicle can only use the 9 m pitches. Street rank 0 = the bottom of a
// column: pitches 17 (column C) and 30 (column E). Tie -> lowest number: 17.
$a = new PitchAllocator([]);
check('single long vehicle goes to the furthest 9 m pitch',
    pitches($a->allocate([res(1, 'g1', 0, 2, 76)])), [1 => 17]);

// Two 5.5 m vehicles overlapping, 3 nights and 1 night. Level-0 pitches and
// their street ranks: 7 (2), 33 (2), 42 (2), 11 (6), 24 (6), 37 (6).
// Longest stay first: the 3-night one takes 7, the 1-night one takes 33.
$a = new PitchAllocator([]);
check('longer stay gets the better pitch',
    pitches($a->allocate([res(1, 'g1', 0, 1, 55), res(2, 'g2', 0, 3, 55)])), [2 => 7, 1 => 33]);

// ── Allocation: fixed stays block pitches ──
$fixed = [['pitch' => 17, 'arrival' => '2030-01-01 12:00:00', 'departure' => '2030-01-10 10:00:00', 'power' => false]];
$a = new PitchAllocator($fixed);
check('a fixed stay on 17 pushes the vehicle to 30',
    pitches($a->allocate([res(1, 'g1', 2, 2, 76)])), [1 => 30]);
check('the same stay after the fixed one leaves 17 free',
    pitches((new PitchAllocator($fixed))->allocate([res(1, 'g1', 9, 2, 76)])), [1 => 17]);

// ── Allocation: power vehicles ──
// Seven overlapping 6.5 m power vehicles. Priority pitches eligible: 4 (0 levels
// up), 13, 26, 39 (1 up), 31 and 9 (2 up; 31 has street rank 0, 9 has rank 4).
// Order of choice: 4, 13, 26, 39, 31, 9, then a plain pitch: 6 (rank 1, ties 32).
$a = new PitchAllocator([]);
$power = [];
for ($i = 1; $i <= 7; $i++) {
    $power[] = res($i, "g{$i}", 0, 2, 65, true);
}
check('power vehicles fill priority pitches first, then plain pitches',
    array_values(pitches($a->allocate($power))), [4, 13, 26, 39, 31, 9, 6]);

// ── Allocation: spacing (panel groups injected for the test) ──
// All priority pitches are taken by fixed power stays, so power vehicles use plain
// pitches. Panel group [6, 8, 32]. Vehicle 1 takes 6. Vehicle 2 would take 32
// (rank 1) but 32 shares a panel with 6, so it takes 22 (rank 4) instead.
$blocked = [];
foreach (PITCHES_POWER as $p) {
    $blocked[] = ['pitch' => $p, 'arrival' => '2030-01-01 00:00:00', 'departure' => '2030-02-01 00:00:00', 'power' => true];
}
$two = [res(1, 'g1', 0, 2, 65, true), res(2, 'g2', 0, 2, 65, true)];
check('without panel groups the second takes 32',
    array_values(pitches((new PitchAllocator($blocked, 3, []))->allocate($two))), [6, 32]);
check('with panel groups the second avoids 32 and takes 22',
    array_values(pitches((new PitchAllocator($blocked, 3, [[6, 8, 32]]))->allocate($two))), [6, 22]);

// ── Allocation: same group stays close ──
// First 9 m vehicle -> 17. Its mate: 16 is one step away, the closest 9 m pitch.
$a = new PitchAllocator([]);
check('group mate goes beside the first (9 m)',
    pitches($a->allocate([res(1, 'same', 0, 2, 76), res(2, 'same', 0, 2, 76)])), [1 => 17, 2 => 16]);

// 5.5 m group: the first takes 7 (5.5 m pitches with street rank 2: 7, 33, 42, 47; lowest number wins).
// Group distance now outranks levels up. Candidates for the mate: pitch 11 (own class, 3 steps: 7-3-2-11)
// and pitch 4 (general pitch, 2 steps: 7-6-4). 6 and 8 are not eligible (2 levels up, not general).
// Closer wins, so the mate takes 4.
$a = new PitchAllocator([]);
check('group mate takes the closest eligible pitch even one level further up (5.5 m)',
    pitches($a->allocate([res(1, 'same', 0, 2, 55), res(2, 'same', 0, 2, 55)])), [1 => 7, 2 => 4]);

// Two 7.5 m vehicles of one person (the real case: pitches 19 and 25 were chosen, 5 steps apart).
// The only pairs of 7.5 m pitches that are neighbours are (40, 41) and (43, 44); both have group distance 2
// in total and 0 levels up. (40, 41) has the lower street rank total (0 + 1 against 3 + 4), so it wins.
// It is reached from scratch AND from the old split, 19 + 25, through the group move of the improvement pass.
$twin = [res(1, 'Alpha', 0, 2, 75), res(2, 'Alpha', 0, 2, 75)];
$sorted = static function (array $decisions): array {
    $p = array_values(pitches($decisions));
    sort($p);
    return $p;
};
check('same person, two 7.5 m vehicles: adjacent 7.5 m pitches (from scratch)',
    $sorted((new PitchAllocator([]))->allocate($twin)), [40, 41]);
$twinHeld = [res(1, 'Alpha', 0, 2, 75) + ['current' => 19], res(2, 'Alpha', 0, 2, 75) + ['current' => 25]];
check('same person, two 7.5 m vehicles: a settled split (19 + 25) is repaired',
    $sorted((new PitchAllocator([]))->allocate($twinHeld)), [40, 41]);

// With 40, 41, 43, 44 held by guests on site, no adjacent 7.5 m pair is left. The best adjacent pair uses a 9 m
// pitch (1 level up): candidates (30, 31), (17, 19), ... all have group distance 2 and 1 level up; (30, 31) has
// street rank total 0 + 0, the lowest, so it wins. Closeness beats the extra level.
$guests = [];
foreach ([40, 41, 43, 44] as $p) {
    $guests[] = ['pitch' => $p, 'arrival' => '2029-12-01 00:00:00', 'departure' => '2030-03-01 00:00:00', 'power' => false];
}
check('no adjacent 7.5 m pair left: the pair takes a 9 m pitch beside a 7.5 m one',
    $sorted((new PitchAllocator($guests))->allocate($twinHeld)), [30, 31]);

// ── Group split repaired by the improvement pass ──
// Only 1, 2, 27, 28 are free among the 9 m pitches (the others hold guests on site).
// Two unrelated 3-night stays are processed first and take 2 and 28 (street rank 2);
// the Rossi pair, 2 nights, is left with 1 and 27: far apart. A swap puts them on
// 1 and 2 (adjacent) and moves one of the others to 27. Group closeness outranks the
// street rank, so the swap is an improvement.
$busy9 = [];
foreach ([3, 14, 15, 16, 17, 29, 30] as $p) {
    $busy9[] = ['pitch' => $p, 'arrival' => '2029-12-01 00:00:00', 'departure' => '2030-03-01 00:00:00', 'power' => false];
}
$split = [
    res(1, 'xa', 0, 3, 85), res(2, 'xb', 0, 3, 85),
    res(3, 'Rossi', 0, 2, 76), res(4, 'Rossi', 0, 2, 76),
];
$without = (new PitchAllocator($busy9, 3, [], 0))->allocate($split);     // improvement pass off
$with    = (new PitchAllocator($busy9, 3, [], 20))->allocate($split);    // improvement pass on
check('without the improvement pass the pair is split',
    pitchDistance($without[3]['pitch'], $without[4]['pitch']) > 1, true);
check('with the improvement pass the pair is adjacent',
    pitchDistance($with[3]['pitch'], $with[4]['pitch']), 1);
check('everybody still has a pitch',
    count(array_filter($with, fn ($d) => $d['pitch'] !== null)), 4);

// ── Stability: a reservation keeps a valid pitch unless a move improves the allocation ──
// R1 (1 night) holds pitch 7. A longer stay R2 (3 nights) arrives on the same dates.
// Recomputed from scratch R2 would take 7 and push R1 to 33; stable, R1 stays and R2 takes 33.
$r1 = ['current' => 7] + res(1, 'a', 0, 1, 55);
$r2 = res(2, 'b', 0, 3, 55);
$stable  = (new PitchAllocator([], 3, [], 20, true))->allocate([$r1, $r2]);
$scratch = (new PitchAllocator([], 3, [], 20, false))->allocate([$r1, $r2]);
check('stable: the first reservation keeps pitch 7', $stable[1]['pitch'], 7);
check('stable: the new longer stay takes the next best, 33', $stable[2]['pitch'], 33);
check('from scratch the longer stay would take 7', $scratch[2]['pitch'], 7);
check('from scratch the first one would be pushed to 33', $scratch[1]['pitch'], 33);

// A pitch that stopped being valid is not kept: a guest on site now holds pitch 7.
$moved = (new PitchAllocator(
    [['pitch' => 7, 'arrival' => '2029-12-31 00:00:00', 'departure' => '2030-01-10 00:00:00', 'power' => false]],
    3, [], 20, true
))->allocate([$r1]);
check('a pitch taken by a guest on site is given up', $moved[1]['pitch'] !== 7 && $moved[1]['pitch'] !== null, true);

// Better fit: a 6.0 m vehicle sits on a 6.5 m pitch (4, one level up) although both
// 6 m pitches (18, 20) are free: its own class is better, so it moves to 18.
$benefit = (new PitchAllocator([], 3, [], 20, true))->allocate([['current' => 4] + res(1, 'a', 0, 2, 60)]);
check('a better fit (own class instead of one level up) moves it to 18', $benefit[1]['pitch'], 18);

// Street position alone IS a reason to move (manager's decision): a 3-night stay on pitch 11
// (street rank 6) goes to 7 (rank 2, the lowest-numbered pitch of the best rank) as soon as
// 7 is free.
$streetOnly = (new PitchAllocator([], 3, [], 20, true))->allocate([['current' => 11] + res(1, 'a', 0, 3, 55)]);
check('a settled stay moves to a pitch further from the street when it is free', $streetOnly[1]['pitch'], 7);

// Dario's case. A 7.2 m vehicle (7.5 m effective, 1 night) holds pitch 12 (street rank 7).
// Every other pitch it could use is blocked by guests on site except 12 and 19; 19 (rank 1)
// is occupied only until the morning of its arrival day, so it is free for the stay.
$blockedForDario = [];
foreach ([1, 2, 3, 5, 9, 14, 15, 16, 17, 25, 27, 28, 29, 30, 31, 38, 40, 41, 43, 44] as $p) {
    $blockedForDario[] = ['pitch' => $p, 'arrival' => '2029-12-01 00:00:00', 'departure' => '2030-03-01 00:00:00', 'power' => false];
}
$blockedForDario[] = ['pitch' => 19, 'arrival' => '2029-12-30 00:00:00', 'departure' => '2030-01-02 10:00:00', 'power' => false];
$dario = ['current' => 12] + res(1, 'Dario', 1, 1, 75);
$step1 = (new PitchAllocator($blockedForDario, 3, [], 20, true))->allocate([$dario]);
check('Dario leaves pitch 12 for the free, further pitch 19', $step1[1]['pitch'], 19);

// Later a 3-night stay arrives on the same dates. The longer stay has priority on the far
// pitch, so Dario goes back to 12.
$longer = res(2, 'Long', 1, 3, 75);
$step2 = (new PitchAllocator($blockedForDario, 3, [], 20, true))->allocate([['current' => 19] + $dario, $longer]);
check('a longer stay takes pitch 19', $step2[2]['pitch'], 19);
check('and Dario is moved back to 12', $step2[1]['pitch'], 12);

// ── Allocation: no usable length / too long ──
$a = new PitchAllocator([]);
$out = $a->allocate([res(1, 'g1', 0, 2, 55), ['effective' => null] + res(2, 'g2', 0, 2, 55), res(3, 'g3', 0, 2, 95)]);
check('missing length gets no pitch', $out[2]['pitch'], null);
check('missing length reason', $out[2]['reason'], 'no usable length');
check('longer than 9 m gets no pitch', $out[3]['pitch'], null);

// ── Ejection chains: the "as many as possible" objective ──
// Seven vehicles of 7.6 m compete for the eleven 9 m pitches, so any set of
// stays whose busiest night holds at most 11 vehicles CAN be assigned in full
// (a classic result: interval overlap graphs are colourable with as many
// colours as their largest clique). Random instances check that the allocator
// finds such an assignment although it processes stays longest-first, which
// is not the order that makes plain greedy colouring work.
mt_srand(7);
$instances = 0;
$incomplete = 0;
$firstBad = null;
while ($instances < 150) {
    $count = mt_rand(12, 34);
    $stays = [];
    for ($i = 1; $i <= $count; $i++) {
        $stays[] = res($i, "g{$i}", mt_rand(0, 14), mt_rand(1, 7), 76, false, '2029-12-' . str_pad((string) mt_rand(1, 28), 2, '0', STR_PAD_LEFT));
    }
    // Busiest night.
    $perNight = array_fill(0, 30, 0);
    foreach ($stays as $s) {
        $first = (int) (new DateTimeImmutable('2030-01-01'))->diff(new DateTimeImmutable(substr($s['arrival'], 0, 10)))->days;
        for ($n = $first; $n < $first + stayNights($s['arrival'], $s['departure']); $n++) {
            $perNight[$n]++;
        }
    }
    if (max($perNight) > 11) {
        continue;   // infeasible instance: not a valid test case
    }
    $instances++;
    $decisions = (new PitchAllocator([]))->allocate($stays);
    $missing = count(array_filter($decisions, fn ($d) => $d['pitch'] === null));
    if ($missing > 0) {
        $incomplete++;
        $firstBad ??= $stays;
    }
}
check("150 feasible random instances all fully assigned ({$incomplete} incomplete)", $incomplete, 0);


// ============================================================
//  The overflow exception: 7.2 / 7.4 m on a 9 m pitch only when no 7.5 m pitch is free
// ============================================================
echo PHP_EOL . '── Overflow exception (7.2 / 7.4 m on the 9 m pitches) ──' . PHP_EOL;

/** A guest on site on one pitch for the whole of the test window: a fixed stay. */
$busy = fn (int $pitch): array => ['pitch' => $pitch, 'arrival' => '2029-12-20 14:00:00', 'departure' => '2030-02-01 10:00:00', 'power' => false];
$sevenHalfAll = [5, 9, 12, 19, 25, 31, 38, 40, 41, 43];   // the ten unprotected 7.5 m pitches
$nineAll      = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];

// 1. Power. A 7.5 m pitch serves a POWER vehicle (more than 4 A) only if it has power: 9 and 31. The other eight 7.5 m pitches cannot host it,
//    and every 9 m pitch can. So a 10 A 7.4 m vehicle takes, in this order: a 7.5 m pitch with power, else a free 9 m pitch (the exception),
//    else (nothing of the two free) a 7.5 m pitch without power. A vehicle that needs no power only ever looks at the 7.5 m pitches first.
$onlyNonPower = array_map($busy, [9, 31]);                         // the two 7.5 m power pitches taken: free 7.5 m pitches have no power
$out = (new PitchAllocator([$busy(5)]))->allocate([res(1, 'a', 0, 2, 74, true)]);
check('10 A 7.4 m, the 7.5 m power pitches 9 and 31 are free: it takes one of them', in_array($out[1]['pitch'], [9, 31], true), true);
$out = (new PitchAllocator($onlyNonPower))->allocate([res(1, 'a', 0, 2, 74, true)]);
check('10 A 7.4 m, only 7.5 m pitches WITHOUT power are free and 9 m pitches are free: it takes a 9 m pitch', in_array($out[1]['pitch'], $nineAll, true), true);
check('...and the report says it is the exception', str_contains($out[1]['reason'], 'overflow exception'), true);
$out = (new PitchAllocator(array_merge($onlyNonPower, array_map($busy, $nineAll))))->allocate([res(1, 'a', 0, 2, 74, true)]);
check('10 A 7.4 m, only 7.5 m pitches without power free and every 9 m pitch taken: the last resort is a 7.5 m pitch without power',
    [in_array($out[1]['pitch'], $sevenHalfAll, true), in_array($out[1]['pitch'], [9, 31], true), str_contains($out[1]['reason'], 'last resort')], [true, false, true]);
$out = (new PitchAllocator($onlyNonPower))->allocate([res(1, 'a', 0, 2, 74, false)]);
check('4 A 7.4 m (no power needed), the same free pitches: a 7.5 m pitch, never a 9 m one', in_array($out[1]['pitch'], $sevenHalfAll, true), true);
// One non-power 7.5 m pitch (43) left, every other 7.5 m pitch taken, 9 m pitches free: the vehicle without power takes 43, the 10 A one a 9 m pitch.
$oneLeft = array_map($busy, array_diff($sevenHalfAll, [43]));
$out = (new PitchAllocator($oneLeft))->allocate([res(1, 'a', 0, 2, 74, true, '2029-11-01'), res(2, 'b', 0, 2, 74, false, '2029-12-01')]);
check('one 7.5 m pitch without power left: the 4 A vehicle takes it, the 10 A vehicle (booked first) goes to a 9 m pitch',
    [$out[2]['pitch'], in_array($out[1]['pitch'], $nineAll, true)], [43, true]);

// 2. Every 7.5 m pitch is taken (guests on site): the 7.4 m vehicle gets a 9 m pitch.
$full75 = array_map($busy, $sevenHalfAll);
$out = (new PitchAllocator($full75))->allocate([res(1, 'a', 0, 2, 74)]);
check('every 7.5 m pitch taken: a 7.4 m vehicle gets a 9 m pitch', in_array($out[1]['pitch'], $nineAll, true), true);
check('...and the report says why', str_contains($out[1]['reason'], 'overflow exception'), true);
$out = (new PitchAllocator($full75))->allocate([res(1, 'a', 0, 2, 72)]);
check('same for 7.2 m', in_array($out[1]['pitch'], $nineAll, true), true);

// 3. The exception is for 7.2 and 7.4 only: 7.0 m has no 7 m pitch (all busy) and gets the 7.5 m class if free, never a 9 m pitch.
$sevenAll = [10, 13, 23, 26, 35, 36, 39, 45, 46, 48, 49];   // every 7 m pitch (the engine's allocator sees 45-49 too: the manager closes them by freezes)
$out = (new PitchAllocator(array_merge(array_map($busy, $sevenAll), $full75)))->allocate([res(1, 'a', 0, 2, 70)]);
check('7.0 m with every 7 m and 7.5 m pitch taken: NO pitch (the exception is not for 7.0 m)', $out[1]['pitch'], null);

// 4. A real 9 m vehicle always wins the 9 m pitches: one 9 m pitch free, a 7.8 m and a 7.4 m vehicle want it.
$tenTaken = array_map($busy, array_merge($sevenHalfAll, array_slice($nineAll, 0, 10)));
$out = (new PitchAllocator($tenTaken))->allocate([res(1, 'a', 0, 2, 74, false, '2029-11-01'), res(2, 'b', 0, 2, 78, false, '2029-12-01')]);
check('one 9 m pitch left, 7.4 m booked first, 7.8 m booked later: the 7.8 m gets it, the 7.4 m gets nothing',
    [$out[1]['pitch'], $out[2]['pitch'] === $nineAll[10]], [null, true]);

// 5. The pitch is the leftover: two 9 m pitches left, a 7.8 and two 7.4 m vehicles: 7.8 first, the first 7.4 the other, the last 7.4 none.
$nineTaken = array_map($busy, array_merge($sevenHalfAll, array_slice($nineAll, 0, 9)));
$out = (new PitchAllocator($nineTaken))->allocate([res(1, 'a', 0, 2, 74), res(2, 'b', 0, 2, 74), res(3, 'c', 0, 2, 78)]);
check('two 9 m pitches left: the 7.8 m and one 7.4 m are placed, the other 7.4 m has none',
    [in_array($out[3]['pitch'], [$nineAll[9], $nineAll[10]], true), count(array_filter([$out[1]['pitch'], $out[2]['pitch']], fn ($p) => $p === null))], [true, 1]);

// 6. Only for the days when the 7.5 m pitches are full: a stay after the guests on site leave goes back to a 7.5 m pitch.
$leaving = array_map(fn (int $p): array => ['pitch' => $p, 'arrival' => '2029-12-20 14:00:00', 'departure' => '2030-01-03 10:00:00', 'power' => false], $sevenHalfAll);
$early = (new PitchAllocator($leaving))->allocate([res(1, 'a', 0, 2, 74), res(2, 'b', 4, 2, 74)]);
check('stay on 01-02 January (7.5 m full): a 9 m pitch; stay from 05 January (7.5 m free again): a 7.5 m pitch',
    [in_array($early[1]['pitch'], $nineAll, true), in_array($early[2]['pitch'], $sevenHalfAll, true)], [true, true]);

// 7. Stability: running again with the pitch it holds keeps it; and a 7.5 m pitch that frees up takes the vehicle back.
$first = (new PitchAllocator($full75))->allocate([res(1, 'a', 0, 2, 74)]);
$held  = $first[1]['pitch'];
$again = (new PitchAllocator($full75))->allocate([array_merge(res(1, 'a', 0, 2, 74), ['current' => $held])]);
check('the vehicle keeps the 9 m pitch it holds while the 7.5 m pitches stay full', $again[1]['pitch'], $held);
$freed = (new PitchAllocator(array_slice($full75, 1)))->allocate([array_merge(res(1, 'a', 0, 2, 74), ['current' => $held])]);
check('one 7.5 m pitch frees up: the vehicle moves back to it on the next run', $freed[1]['pitch'], $sevenHalfAll[0]);

// 8. Group: two 7.4 m vehicles of one group, 7.5 m full: both on 9 m pitches, side by side when possible.
$pair = (new PitchAllocator($full75))->allocate([res(1, 'g', 0, 2, 74), res(2, 'g', 0, 2, 74)]);
check('a group of two 7.4 m vehicles with 7.5 m full: both on 9 m pitches, one step apart',
    [in_array($pair[1]['pitch'], $nineAll, true), in_array($pair[2]['pitch'], $nineAll, true), pitchDistance($pair[1]['pitch'], $pair[2]['pitch'])], [true, true, 1]);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
