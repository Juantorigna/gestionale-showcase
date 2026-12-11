<?php
declare(strict_types=1);

// ============================================================
//  pitch_lock_test.php — Command-line tests for the "locked reservation" rule
//
//  Run from the repository root (no database needed):
//      php tests/pitch_lock_test.php
//
//  Covers:
//    1. The allocator never moves a fixed stay: a locked 5.5 m van on a 9 m pitch
//       keeps it, and an 8.0 m camper on the same nights goes elsewhere. This is
//       what a lock relies on: engineLoad() puts a locked reservation in $fixed.
//    2. engineLockClashes(): which overlaps are reported (half-open dates, open-ended
//       freezes, two locked stays reported once, other pitches ignored).
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_engine.php';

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

/** A fixed stay as engineLoad() builds it. */
function fixedStay(int $pitch, string $arrival, ?string $departure, array $extra = []): array
{
    return ['pitch' => $pitch, 'arrival' => $arrival, 'departure' => $departure, 'power' => false, 'effective' => null] + $extra;
}

// ── 1. The allocator respects a fixed (locked) stay ──
// The 5.5 m van is locked on 17, the furthest 9 m pitch, which the engine would normally keep for long vehicles.
// The 8.0 m camper, same nights, would take 17 first (see pitch_freeze_test.php: 17, then 30, then 3).
$van = fixedStay(17, '2030-07-01 14:00:00', '2030-07-05 10:00:00', ['effective' => effectiveLengthTenths(5.5)]);
$camper = [
    'id' => 1, 'group' => 'Camper|a|d', 'arrival' => '2030-07-01 14:00:00', 'departure' => '2030-07-05 10:00:00',
    'booked' => '2030-01-01', 'effective' => effectiveLengthTenths(8.0), 'power' => false, 'current' => null,
];
$decisions = (new PitchAllocator([$van]))->allocate([$camper]);
check('camper does not get 17, held by the locked van', ($decisions[1]['pitch'] ?? null) !== 17, true);
check('camper gets the next best 9 m pitch (30)', $decisions[1]['pitch'] ?? null, 30);

// ── 2. engineLockClashes() ──
$locked = fixedStay(12, '2030-07-01 14:00:00', '2030-07-05 10:00:00');
$lockA  = [['label' => 'prenotazioni A', 'index' => 0]];

check('no other stay: no clash',
    engineLockClashes([$locked], $lockA), []);

check('other pitch, same dates: no clash',
    engineLockClashes([$locked, fixedStay(13, '2030-07-01 14:00:00', '2030-07-05 10:00:00')], $lockA), []);

check('guest leaving exactly when the locked one arrives: no clash (half-open)',
    engineLockClashes([$locked, fixedStay(12, '2030-06-28 14:00:00', '2030-07-01 14:00:00')], $lockA), []);

check('guest on site overlapping: one clash',
    engineLockClashes([$locked, fixedStay(12, '2030-07-03 14:00:00', '2030-07-08 10:00:00')], $lockA),
    ['prenotazioni A: locked on pitch 12, but a guest on site overlaps its stay. Nothing was moved: decide by hand.']);

check('freeze until removed (no end) starting during the stay: clash named as a freeze',
    engineLockClashes([$locked, fixedStay(12, '2030-07-04 00:00:00', null, ['frozen' => true])], $lockA),
    ['prenotazioni A: locked on pitch 12, but a freeze of that pitch overlaps its stay. Nothing was moved: decide by hand.']);

check('freeze ending before the stay: no clash',
    engineLockClashes([$locked, fixedStay(12, '2030-06-01 00:00:00', '2030-06-05 00:00:00', ['frozen' => true])], $lockA), []);

$both = [['label' => 'prenotazioni A', 'index' => 0], ['label' => 'prenotazioni B', 'index' => 1]];
check('two locked stays on the same pitch: reported once, not twice',
    engineLockClashes([$locked, fixedStay(12, '2030-07-02 14:00:00', '2030-07-04 10:00:00')], $both),
    ['prenotazioni A: locked on pitch 12, but prenotazioni B (also locked there) overlaps its stay. Nothing was moved: decide by hand.']);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
