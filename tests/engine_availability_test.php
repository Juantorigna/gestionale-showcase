<?php
declare(strict_types=1);

// ============================================================
//  engine_availability_test.php — The engine reads the manager's blocks; the one thing it may change
//
//  Run from the repository root (no database needed):
//      php tests/engine_availability_test.php
//
//  Uses the real engineAvailability() on a temporary config2.json. Situation: reception 09:15-19:15,
//  30/10/2026 full, fourteen guests leave on 31/10 (all at the same time, so the engine's arrival
//  hours for 31/10 start exactly at that time). The manager has the manager's own blocks in the file. After every
//  engine run with --write the hand-made part must be IDENTICAL to what the manager wrote, with ONE exception: the manager's
//  arrival range for a date is removed when the engine moves it forward (guests extended, space comes later).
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

/** Pitches 1-44 taken on 30/10; these 14 leave on 31/10 at $time, the rest stay until 02/11 07:30. */
function loadedAt(string $time): array
{
    $leaving = [1, 2, 3, 14, 5, 9, 12, 13, 23, 4, 6, 8, 7, 11];
    $fixed = [];
    for ($pitch = 1; $pitch <= 44; $pitch++) {
        $fixed[] = ['pitch' => $pitch, 'arrival' => '2026-10-28 14:00:00',
                    'departure' => in_array($pitch, $leaving, true) ? "2026-10-31 {$time}:00" : '2026-11-02 07:30:00', 'power' => false];
    }

    // 45-49: closed for good by the manager's permanent freezes, as in production (nothing in the code closes them).
    foreach (range(45, 49) as $pitch) {
        $fixed[] = ['pitch' => $pitch, 'arrival' => '2026-01-01 00:00:00', 'departure' => null, 'power' => false, 'frozen' => true, 'recurring' => false];
    }

    return ['fixed' => $fixed, 'movable' => []];
}

$dir  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'engine_availability_test_' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . DIRECTORY_SEPARATOR . 'config2.json';
$now  = new DateTimeImmutable('2026-10-30 08:00:00');

/** What the manager wrote: everything but "auto". */
$handMade = fn (): array => array_diff_key(configRead($file), ['auto' => 1]);

$manager = [
    'arrivalDisabledDates'    => ['25/12/2026', '30/10/2026'],
    'departureDisabledDates'  => [],
    'globalAvailability'      => ['start' => '09:15', 'end' => '19:15'],
    'arrivalTimeRestrictions' => ['31/10/2026' => [['start' => '14:15', 'end' => '19:15']]],
    'lengthRestrictions'      => [['startDate' => '24/12/2026', 'endDate' => '26/12/2026', 'length' => '6.0']],
];
$managerMinusRange = ['arrivalTimeRestrictions' => []] + $manager;   // the same, without the manager's range for 31/10
$hours = fn (): ?array => configRead($file)['auto']['arrivalTimeRestrictions']['31/10/2026'] ?? null;
$form  = fn (): ?array => configMerged(configRead($file))['arrivalTimeRestrictions']['31/10/2026'] ?? null;
$r1415 = [['start' => '14:15', 'end' => '19:15']];
$r1600 = [['start' => '16:00', 'end' => '19:15']];

// ── The engine is NOT stricter than the manager's: the manager's range stays exactly as it is ──
configSaveManual($file, $manager);
$before = $handMade();
engineAvailability(loadedAt('10:00'), [], $now, $file, true);
check('space from 10:00, the manager allows 14:15: nothing written, the manager\'s range untouched', [$hours(), $handMade()], [null, $before]);
engineAvailability(loadedAt('14:15'), [], $now, $file, true);
check('space from exactly 14:15: nothing written, the manager\'s range untouched', [$hours(), $handMade()], [null, $before]);
check('30/10 is the manager\'s already: the engine does not repeat it', configRead($file)['auto']['arrivalDisabledDates'], []);

// ── A dry run only reports ──
$a = engineAvailability(loadedAt('16:00'), [], $now, $file, false);
check('dry run: reports that the manager\'s range would be moved 14:15 -> 16:00', $a['movedForward'], ['31/10/2026' => ['from' => $r1415, 'to' => $r1600]]);
check('dry run: nothing in the file changed', [$hours(), $handMade(), $a['written']], [null, $before, false]);

// ── Guests extend their stay: the space comes only from 16:00. THE EXCEPTION ──
$a = engineAvailability(loadedAt('16:00'), [], $now, $file, true);
check('16:00: the stricter range is in the automatic list', $hours(), $r1600);
check('16:00: the original is recorded', configRead($file)['auto']['arrivalFloors']['31/10/2026'], $r1415);
check('16:00: THE MANAGER\'S 14:15 range is gone from the hand-made part', $handMade()['arrivalTimeRestrictions'], []);
check('16:00: everything else of the manager\'s is byte for byte what the manager wrote', array_diff_key($handMade(), ['arrivalTimeRestrictions' => 1]), array_diff_key($manager, ['arrivalTimeRestrictions' => 1]));
check('16:00: the form receives 16:00-19:15', $form(), $r1600);
check('16:00: reported as moved forward', array_keys($a['movedForward']), ['31/10/2026']);

// ── The next runs: the engine's entry follows the space but NEVER goes earlier than the manager's original 14:15 ──
$afterTakeover = $handMade();
engineAvailability(loadedAt('16:00'), [], $now, $file, true);
check('same situation again: nothing more to take over, nothing changes', [$hours(), $handMade()], [$r1600, $afterTakeover]);
engineAvailability(loadedAt('14:15'), [], $now, $file, true);
check('space back from 14:15: the automatic entry returns to the manager\'s original 14:15-19:15 and stays', [$hours(), $form()], [$r1415, $r1415]);
engineAvailability(loadedAt('10:00'), [], $now, $file, true);
check('space from 10:00: still the manager\'s original 14:15, never earlier', [$hours(), $form()], [$r1415, $r1415]);
check('the manager\'s other blocks are intact through all of it', array_diff_key($handMade(), ['arrivalTimeRestrictions' => 1]), array_diff_key($manager, ['arrivalTimeRestrictions' => 1]));
engineAvailability(loadedAt('16:00'), [], $now, $file, true);
check('and forward again when the space is late again', $hours(), $r1600);

// ── The manager sets a new range of their own for that date: the manager's is the base again ──
configSaveManual($file, array_replace($handMade(), ['arrivalTimeRestrictions' => ['31/10/2026' => [['start' => '15:00', 'end' => '19:15']]]]));
engineAvailability(loadedAt('10:00'), [], $now, $file, true);
check('new range 15:00 by hand, space from 10:00: the manager\'s stays, the engine\'s entry is withdrawn', [$hours(), $handMade()['arrivalTimeRestrictions']], [null, ['31/10/2026' => [['start' => '15:00', 'end' => '19:15']]]]);
check('...and the record of the old original is dropped with it', array_key_exists('arrivalFloors', configRead($file)['auto']), false);

// ── A date nobody set anything for: a plain engine range, nothing to take over, nothing recorded ──
$fresh = $dir . DIRECTORY_SEPARATOR . 'fresh.json';
configSaveManual($fresh, $managerMinusRange);
engineAvailability(loadedAt('16:00'), [], $now, $fresh, true);
check('no range of the manager\'s for the date: the engine writes 16:00-19:15 and records nothing', [configRead($fresh)['auto']['arrivalTimeRestrictions']['31/10/2026'] ?? null, array_key_exists('arrivalFloors', configRead($fresh)['auto'])], [$r1600, false]);

// ── The manager deletes the automatic hours in Blocco Date (the cross), which also clears the record of the manager's original ──
configSaveManual($file, array_replace($handMade(), ['arrivalTimeRestrictions' => []]) + ['autoDismissed' => ['dates' => [], 'hours' => ['31/10/2026'], 'lengths' => []]]);
engineAvailability(loadedAt('16:00'), [], $now, $file, true);
check('deleted: no hours, no record, and the engine does not write them again', [$hours(), array_key_exists('arrivalFloors', configRead($file)['auto']), $form()], [null, false, null]);

// ── updatedAt is the time of the last RUN, not of the last change ──
$stamp  = fn (): ?string => configRead($file)['auto']['updatedAt'] ?? null;
$blocks = fn (): array => array_diff_key(configRead($file)['auto'], ['updatedAt' => 1]);
engineAvailability(loadedAt('16:00'), [], new DateTimeImmutable('2026-10-31 09:00:00'), $file, true);
$blocksBefore = $blocks();
$a = engineAvailability(loadedAt('16:00'), [], new DateTimeImmutable('2026-10-31 09:15:00'), $file, true);
check('same result, later run: not "changed" but the file is saved', [$a['changed'], $a['written']], [false, true]);
check('same result, later run: updatedAt moves to the new run time', $stamp(), '2026-10-31 09:15:00');
check('same result, later run: the blocks are identical', $blocks(), $blocksBefore);
$a = engineAvailability(loadedAt('16:00'), [], new DateTimeImmutable('2026-10-31 09:30:00'), $file, false);
check('dry run: updatedAt does not move', $stamp(), '2026-10-31 09:15:00');

// ── No manager's file at all: the engine behaves as before ──
unlink($file);
$a = engineAvailability(loadedAt('16:00'), [], $now, $file, false);
check('no file (so no reception hours known): only the night rule applies, 30/10 blocked and no arrival hours', [$a['auto']['arrivalDisabledDates'], $a['auto']['arrivalTimeRestrictions'] ?? null], [['30/10/2026'], null]);

foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($dir);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
