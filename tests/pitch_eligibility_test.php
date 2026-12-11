<?php
declare(strict_types=1);

// ============================================================
//  pitch_eligibility_test.php — Command-line tests for
//  pitch_inventory.php and pitch_eligibility.php
//
//  Run from the repository root:
//      php tests/pitch_eligibility_test.php
//
//  Every expected list below was derived by hand from the rules in
//  docs/auto_piazzola_rules.md, NOT by running the code. A test that
//  copies the code's own output proves nothing.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_eligibility.php';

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

// ── Inventory integrity ──
$inventory = pitchInventory();
check('49 pitches', count($inventory), 49);
check('every pitch 1-49 present', array_keys($inventory), range(1, 49));

$perClass = array_count_values(array_column($inventory, 'length'));
ksort($perClass);
check('pitches per class', $perClass, [55 => 7, 60 => 2, 65 => 5, 68 => 2, 70 => 11, 75 => 11, 90 => 11]);

// Each pitch must appear in exactly one column.
$inColumns = array_merge(...array_values(pitchColumns()));
sort($inColumns);
check('columns cover each pitch once', $inColumns, range(1, 49));

// ── Neighbours ──
check('neighbours of 19', pitchNeighbours(19), [17, 18, 20]);
check('neighbours of 17', pitchNeighbours(17), [16, 18, 19]);
check('neighbours of 9', pitchNeighbours(9), [2, 3, 8, 10]);
check('neighbours of 44 (column G, no side neighbour)', pitchNeighbours(44), [43]);
check('unknown pitch has no neighbours', pitchNeighbours(99), []);

$symmetric = true;
foreach (array_keys($inventory) as $a) {
    foreach (pitchNeighbours($a) as $b) {
        if (!in_array($a, pitchNeighbours($b), true)) {
            $symmetric = false;
        }
    }
}
check('neighbour relation is symmetric', $symmetric, true);

// ── Vehicle level ──
check('level of 5.5 m', vehicleLevel(55), 0);
check('level of 6.0 m', vehicleLevel(60), 1);
check('level of 6.5 m', vehicleLevel(65), 2);
check('level of 6.8 m shares level 2', vehicleLevel(68), 2);
check('level of 7.0 m', vehicleLevel(70), 3);
check('level of 7.5 m', vehicleLevel(75), 4);
check('level of 7.6 m is the 9 m class', vehicleLevel(76), 5);
check('nothing fits above 9 m', vehicleLevel(91), null);

// ── Eligible pitches ──
// Pitches 45-49 are ordinary pitches here: no rule of the code keeps them out. The manager closes them with
// permanent freezes (map sidebar), so they appear in these lists (47 is 5.5 m, 45 46 48 49 are 7.0 m).
// Pitch 10 is a 7 m pitch (manager, 26/11/2026; it matches PITCH_CONFIG in main/js/mappa.js).
// 5.5 m: levels 0-1 (7, 11, 24, 33, 37, 42 | 18, 20) + general 4, 13, 26, 39 + 47.
$e55 = [4, 7, 11, 13, 18, 20, 24, 26, 33, 37, 39, 42, 47];
check('5.5 m, no power', eligiblePitches(55, false), $e55);
check('5.5 m, power (no extra pitch within 2 levels)', eligiblePitches(55, true), $e55);

// 6.0 m: levels 1-2 (18, 20 | 4, 6, 8, 22, 32 | 21, 34) + general 13, 26, 39. Pitch 10 (7 m) is two levels up: no.
$e60 = [4, 6, 8, 13, 18, 20, 21, 22, 26, 32, 34, 39];
check('6.0 m, no power', eligiblePitches(60, false), $e60);
check('6.0 m, power', eligiblePitches(60, true), $e60);

// 6.5 m: levels 2-3 (4, 6, 8, 22, 32 | 21, 34 | 10, 13, 23, 26, 35, 36, 39).
$e65 = [4, 6, 8, 10, 13, 21, 22, 23, 26, 32, 34, 35, 36, 39, 45, 46, 48, 49];
check('6.5 m, no power', eligiblePitches(65, false), $e65);
// Power adds the priority pitches of level 4: 9 and 31 (44 is protected).
check('6.5 m, power reaches 9 and 31', eligiblePitches(65, true), [4, 6, 8, 9, 10, 13, 21, 22, 23, 26, 31, 32, 34, 35, 36, 39, 45, 46, 48, 49]);

// 6.8 m (declared 6.5): needs 6.8 or longer, so the 6.8 pitches 21 and 34 and
// the 7 m class. Pitch 4 (6.5 m) is too short.
check('6.8 m, no power', eligiblePitches(68, false), [10, 13, 21, 23, 26, 34, 35, 36, 39, 45, 46, 48, 49]);
check('6.8 m, power', eligiblePitches(68, true), [9, 10, 13, 21, 23, 26, 31, 34, 35, 36, 39, 45, 46, 48, 49]);

// 7.0 m: levels 3-4 (10, 13, 23, 26, 35, 36, 39 | 5, 9, 12, 19, 25, 31, 38, 40, 41, 43).
// Pitch 44 (7.5 m) is protected; the 9 m pitches are protected.
$e70 = [5, 9, 10, 12, 13, 19, 23, 25, 26, 31, 35, 36, 38, 39, 40, 41, 43, 45, 46, 48, 49];
check('7.0 m, no power', eligiblePitches(70, false), $e70);
check('7.0 m, power (9 m pitches stay protected)', eligiblePitches(70, true), $e70);

// 7.5 m: levels 4-5 = every 7.5 m and 9 m pitch, protected ones included.
$e75 = [1, 2, 3, 5, 9, 12, 14, 15, 16, 17, 19, 25, 27, 28, 29, 30, 31, 38, 40, 41, 43, 44];
check('7.5 m, no power', eligiblePitches(75, false), $e75);
check('7.5 m, power', eligiblePitches(75, true), $e75);

// Above 7.5 m: only the 9 m pitches are long enough.
$e76 = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];
check('7.6 m', eligiblePitches(76, false), $e76);
check('9.0 m', eligiblePitches(90, true), $e76);
check('longer than 9 m', eligiblePitches(91, false), []);

// ── Declared lengths between the pitch classes (R1: the length is final, nothing is added) ──
// Derived by hand: a pitch must be at least as long as the vehicle, at most one level up (general pitches: any level),
// and protected pitches (1-3, 14-17, 27-30, 44) need 7.5 m or more.
check('5.0 m fits exactly what 5.5 m does (every pitch is long enough)', eligiblePitches(50, false), $e55);
check('5.6 m: the 5.5 m pitches are too short; 6 m, 6.5 m, 6.8 m and the general pitches remain', eligiblePitches(56, false), $e60);
check('6.6 m: the 6.5 m pitches are too short; 6.8 m and 7 m remain (13, 26, 39 are general and 7 m)',
    eligiblePitches(66, false), [10, 13, 21, 23, 26, 34, 35, 36, 39, 45, 46, 48, 49]);
check('7.2 m: only the 7.5 m pitches that are not protected (44 and the 9 m pitches need 7.5 m)',
    eligiblePitches(72, false), [5, 9, 12, 19, 25, 31, 38, 40, 41, 43]);
check('pitch 4 (6.5 m, general) fits 6.5 m but not 6.6 m', [pitchIsEligible(65, false, 4), pitchIsEligible(66, false, 4)], [true, false]);
check('pitches 13, 26, 39 (7 m, general) fit 7.0 m but not 7.2 m', [pitchIsEligible(70, false, 13), pitchIsEligible(72, false, 13)], [true, false]);

// ── Individual rules ──
check('pitch 47 (5.5 m) is an ordinary pitch: eligible for a 5.5 m vehicle', pitchIsEligible(55, false, 47), true);
check('pitch 45 (7.0 m) is an ordinary pitch: too short for 7.5 m', [pitchIsEligible(70, false, 45), pitchIsEligible(75, false, 45)], [true, false]);
check('5.5 m never on a 7.5 m power pitch', pitchIsEligible(55, true, 9), false);
check('5.5 m may use general pitch 13', pitchIsEligible(55, false, 13), true);
check('6.5 m non-power does not reach 7.5 m pitch 9', pitchIsEligible(65, false, 9), false);
check('protected 44 refuses 7.0 m', pitchIsEligible(70, true, 44), false);
check('unknown pitch', pitchIsEligible(55, false, 0), false);

// ── The overflow exception: 7.2 and 7.4 m may also use the 9 m pitches (and only when asked with the flag) ──
$nineM = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];
check('strict rule (default): 7.4 m never on a 9 m pitch', array_map(fn (int $p): bool => pitchIsEligible(74, false, $p), $nineM), array_fill(0, 11, false));
check('with the exception: 7.4 m on every 9 m pitch', array_map(fn (int $p): bool => pitchIsEligible(74, false, $p, true), $nineM), array_fill(0, 11, true));
check('with the exception: 7.2 m on a 9 m pitch', pitchIsEligible(72, false, 14, true), true);
check('7.2 m with the exception: the ten unprotected 7.5 m pitches plus the eleven 9 m ones',
    eligiblePitches(72, false, true), array_merge([1, 2, 3], [5, 9, 12], [14, 15, 16, 17], [19, 25], [27, 28, 29, 30], [31, 38, 40, 41, 43]));
check('without the flag, eligiblePitches is unchanged', eligiblePitches(72, false), [5, 9, 12, 19, 25, 31, 38, 40, 41, 43]);
check('pitch 44 (7.5 m, protected) is NOT opened: the exception is the 9 m pitches only', [pitchIsEligible(74, false, 44, true), pitchOverflowException(74, 44)], [false, false]);
check('7.0 m gets no exception', pitchIsEligible(70, true, 14, true), false);
check('7.6 m needs none: eligible with or without the flag', [pitchIsEligible(76, false, 14), pitchIsEligible(76, false, 14, true)], [true, true]);
check('6.4 m gets no exception (and a 9 m pitch is two levels up anyway)', pitchIsEligible(64, true, 14, true), false);
check('pitchOverflowException: 7.2 and 7.4 on 9 m only', [pitchOverflowException(72, 1), pitchOverflowException(74, 30), pitchOverflowException(76, 1), pitchOverflowException(74, 5), pitchOverflowException(70, 1)], [true, true, false, false, false]);
check('the reason names the 7.4 m case as one level up',
    pitchEligibilityReason(74, false, 14, true), ['eligible' => true, 'reason' => '1 level(s) up, 1 allowed']);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
