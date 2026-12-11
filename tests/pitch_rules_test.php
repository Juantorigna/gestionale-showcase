<?php
declare(strict_types=1);

// ============================================================
//  pitch_rules_test.php — Command-line tests for pitch_rules.php
//
//  Run from the repository root:
//      php tests/pitch_rules_test.php
//
//  Not web-reachable by design: tests/ must never be deployed to
//  the live web root. Exit code 0 = all passed, 1 = failures.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_rules.php';

$failures = 0;

// Compare actual with expected and print one line per check.
function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    $ok = ($actual === $expected);
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label
        . ($ok ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')')
        . PHP_EOL;
}

// ── R1: the declared length is final. Pairs of [declared metres, expected tenths] ──
// A list of pairs, not an array keyed by the float: PHP truncates float
// array keys to integers (5.0, 5.2 and 5.5 would all become key 5).
// Nothing is added to the length: 7.0 m stays 7.0 m (before, it was rounded up to 7.5 m).
$lengthCases = [
    [5.0, 50], [5.2, 52], [5.4, 54],
    [5.5, 55], [5.6, 56], [5.9, 59],
    [6.0, 60], [6.4, 64],
    [6.5, 65], [6.6, 66], [6.8, 68], [6.9, 69],
    [7.0, 70], [7.4, 74],
    [7.5, 75], [7.6, 76], [9.0, 90],
    [4.8, 48],
];
foreach ($lengthCases as [$declared, $expected]) {
    check("length of {$declared} m", effectiveLengthTenths($declared), $expected);
}
check('null length', effectiveLengthTenths(null), null);
check('zero length', effectiveLengthTenths(0.0), null);

// FLOAT trap: 6.4 stored as a 32-bit FLOAT reads back as 6.4000001...
check('float noise 6.4000001', effectiveLengthTenths(6.4000001), 64);

// ── Power vehicle: Corrente above 4 A (stored as text, may be empty) ──
check('Corrente 4 is not power', isPowerVehicle('4'), false);
check('Corrente 7 is power', isPowerVehicle('7'), true);
check('Corrente 10 as int is power', isPowerVehicle(10), true);
check('Corrente 16 is power', isPowerVehicle('16'), true);
check('Corrente null is not power', isPowerVehicle(null), false);
check('Corrente empty text is not power', isPowerVehicle(''), false);

// ── Overlap rule ──
check('same-day turnover does not collide',
    stayIntervalsOverlap('2026-07-01 14:00:00', '2026-07-03 10:00:00', '2026-07-03 14:00:00', '2026-07-05 10:00:00'), false);
check('departure equals next arrival does not collide',
    stayIntervalsOverlap('2026-07-01 12:00:00', '2026-07-03 12:00:00', '2026-07-03 12:00:00', '2026-07-05 12:00:00'), false);
check('partial overlap collides',
    stayIntervalsOverlap('2026-07-01 12:00:00', '2026-07-04 12:00:00', '2026-07-03 12:00:00', '2026-07-06 12:00:00'), true);
check('nested stay collides',
    stayIntervalsOverlap('2026-07-01 12:00:00', '2026-07-10 12:00:00', '2026-07-03 12:00:00', '2026-07-05 12:00:00'), true);
check('open-ended stay collides with later stay',
    stayIntervalsOverlap('2026-01-01 00:00:00', null, '2026-07-03 12:00:00', '2026-07-05 12:00:00'), true);
check('open-ended stay does not collide with earlier stay',
    stayIntervalsOverlap('2026-07-10 00:00:00', null, '2026-07-03 12:00:00', '2026-07-05 12:00:00'), false);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
