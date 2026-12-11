<?php
declare(strict_types=1);

// ============================================================
//  freeze_windows_test.php — Weekly freezes count as busy, and existing guests are moved out
//
//  Run from the repository root (no database needed):
//      php tests/freeze_windows_test.php
//
//  The situation (the manager's): on Sunday some pitches must be empty from 08:30, when reception opens, until
//  14:15. Nobody can leave before opening, so nobody can sleep there on Saturday night. Therefore:
//    • Saturday night counts as BUSY for those pitches, with no vehicle on them, in the total and per length class;
//    • from 14:15 on Sunday they take arrivals again;
//    • a reservation that already sits there is moved to another pitch.
//  Today is Friday 2026-10-30, so Saturday is 31/10 and Sunday 01/11.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_engine.php';

date_default_timezone_set('Europe/Rome');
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

$dir  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'freeze_windows_test_' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . DIRECTORY_SEPARATOR . 'config2.json';
$now  = new DateTimeImmutable('2026-10-30 10:00:00');

/** config2.json with the given reception hours (null = no globalAvailability at all). */
$writeConfig = function (?array $reception) use ($file): void {
    configSaveManual($file, [
        'arrivalDisabledDates' => [], 'departureDisabledDates' => [],
        'globalAvailability' => $reception ?? [],
        'arrivalTimeRestrictions' => [], 'lengthRestrictions' => [],
    ]);
};

/** Weekly entries: these pitches, every Sunday 08:30-14:15, from today until removed. */
$sunday = fn (array $pitches, ?array $repeat = null): array => array_map(
    fn (int $i, int $p): array => [
        'id' => sprintf('%012x', $i + 1), 'pitch' => $p, 'from' => '2026-10-30', 'to' => null, 'note' => '', 'created' => '',
        'repeat' => $repeat ?? ['days' => [7], 'start' => '08:30', 'end' => '14:15'],
    ],
    array_keys($pitches),
    $pitches
);

/** The manager's permanent freezes of 45-49 (nothing in the code closes those pitches): added to every situation below. */
$ownFreezes = array_map(
    fn (int $p): array => ['id' => sprintf('0b%010x', $p), 'pitch' => $p, 'from' => '2026-01-01', 'to' => null, 'note' => 'Uso proprio', 'created' => ''],
    range(45, 49)
);

/** The availability the engine would write for those freezes: [date blocked?, length blocks of Saturday, Sunday date-wide hours, Sunday disabled?, Sunday timed length rules]. */
$availability = function (array $freezes) use ($now, $file, $ownFreezes): array {
    $fixed = pitchFreezeAsFixedStays(array_merge($ownFreezes, $freezes), '2026-10-30', '2027-12-01');
    $auto  = engineAvailability(['fixed' => $fixed, 'movable' => []], [], $now, $file, false)['auto'];
    $saturday = array_values(array_filter($auto['lengthRestrictions'], fn (array $r): bool => $r['startDate'] === '31/10/2026'));

    return [
        in_array('31/10/2026', $auto['arrivalDisabledDates'], true),
        array_column($saturday, 'length'),
        $auto['arrivalTimeRestrictions']['01/11/2026'] ?? null,
        in_array('01/11/2026', $auto['arrivalDisabledDates'], true),
        // Sunday's timed length rules: only the length classes that open later than the rest wait for their own hour.
        array_values(array_map(fn (array $r): string => "{$r['length']} {$r['startTime']}-{$r['endTime']}",
            array_filter($auto['lengthRestrictions'], fn (array $r): bool => $r['startDate'] === '01/11/2026' && isset($r['startTime'])))),
    ];
};
$nine = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];
$from1415 = [['start' => '14:15', 'end' => '19:15']];

// ── Busy nights, with reception 08:30-19:15 ──
$writeConfig(['start' => '08:30', 'end' => '19:15']);
check('every pitch closed on Sunday: Saturday is a full date, Sunday opens at 14:15',
    $availability($sunday(range(1, 44))), [true, [], $from1415, false, []]);
check('one pitch closed: nothing changes, the others are free',
    $availability($sunday([12])), [false, [], null, false, []]);
// Per-length hours: only 7.6-8.0 m wait for 14:15 (from reception opening 08:30); the shorter lengths are not held back.
check('all eleven 9 m pitches closed: Saturday blocks 7.6 7.8 8.0 (their length class), Sunday: only those lengths wait until 14:15',
    $availability($sunday($nine)), [false, ['7.6', '7.8', '8.0'], null, false, ['7.6 08:30-14:15', '7.8 08:30-14:15', '8.0 08:30-14:15']]);
check('9 m plus the general pitches closed: the same lengths',
    $availability($sunday(array_merge($nine, [4, 13, 26, 39]))), [false, ['7.6', '7.8', '8.0'], null, false, ['7.6 08:30-14:15', '7.8 08:30-14:15', '8.0 08:30-14:15']]);
// 7.0 m is no longer rounded up to 7.5 m: it still fits the 7 m pitches 23, 35, 36 (13, 26, 39 are closed), so it stays open.
check('every 7.5 m, 9 m and general pitch closed: 7.2 to 8.0 m blocked on Saturday, 7.0 m still has the 7 m pitches 23, 35, 36',
    $availability($sunday(array_merge($nine, [4, 13, 26, 39, 5, 9, 12, 19, 25, 31, 38, 40, 41, 43, 44])))[1], ['7.2', '7.4', '7.6', '7.8', '8.0']);

// ── Other kinds of repeat ──
$wholeSunday = $availability($sunday(range(1, 44), ['days' => [7], 'start' => null, 'end' => null]));
check('whole Sunday (no hours): Saturday AND Sunday are full dates', [$wholeSunday[0], $wholeSunday[3]], [true, true]);
check('a Wednesday afternoon (12:00-16:00) takes no night: a guest can leave at 08:30 or arrive at 19:15',
    $availability($sunday(range(1, 44), ['days' => [3], 'start' => '12:00', 'end' => '16:00']))[0], false);

// ── The strict rule: leaving exactly at opening does not free the pitch ──
$writeConfig(['start' => '08:00', 'end' => '19:15']);
check('reception opens at 08:00, before the 08:30 window: a guest can still leave in time, Saturday stays open',
    $availability($sunday(range(1, 44)))[0], false);
$writeConfig(['start' => '08:30', 'end' => '19:15']);
check('reception opens at 08:30 = the window start: nobody can leave before it, Saturday is busy',
    $availability($sunday(range(1, 44)))[0], true);

// ── No reception hours in config2.json: the fallback 08:30-19:15 keeps the nights busy, arrival hours are off ──
$writeConfig(null);
$noHours = $availability($sunday(range(1, 44)));
check('no reception hours configured: Saturday is still busy', $noHours[0], true);
check('no reception hours configured: no arrival range is written', $noHours[2], null);

// ── One-off freezes now also close the night BEFORE they start (what the allocator already enforced) ──
$writeConfig(['start' => '08:30', 'end' => '19:15']);
$oneOff = array_map(fn (int $p): array => ['id' => sprintf('%012x', $p), 'pitch' => $p, 'from' => '2026-11-01', 'to' => '2026-11-02', 'note' => '', 'created' => ''], range(1, 44));
check('every pitch frozen for the whole of Sunday 01/11 (one-off): Saturday 31/10 is busy too', $availability($oneOff)[0], true);
check('...and so is Sunday itself', $availability($oneOff)[3], true);

// ── The allocator: guests are moved out of a weekly window, and arrive again when it ends ──
$vehicle = ['id' => 1, 'group' => 'g', 'booked' => '2026-10-01', 'effective' => 80, 'power' => false];
$place = function (array $freezes, string $arrival, string $departure, ?int $current = null) use ($vehicle): ?int {
    $fixed = pitchFreezeAsFixedStays($freezes, '2026-10-30', '2027-12-01');
    $v = [['arrival' => $arrival, 'departure' => $departure, 'current' => $current] + $vehicle];
    return (new PitchAllocator($fixed))->allocate($v)[1]['pitch'];
};
check('an 8 m vehicle with no freeze takes pitch 17 (furthest 9 m)', $place([], '2026-10-31 15:00:00', '2026-11-01 10:00:00'), 17);
check('already on 17 for Saturday night, which is closed on Sunday morning: it is moved to 30',
    $place($sunday([17]), '2026-10-31 15:00:00', '2026-11-01 10:00:00', 17), 30);
check('already on 17 but arriving Sunday 14:15: it stays (the window is over)',
    $place($sunday([17]), '2026-11-01 14:15:00', '2026-11-03 10:00:00', 17), 17);
check('arriving Sunday 14:14 on 17: moved',
    $place($sunday([17]), '2026-11-01 14:14:00', '2026-11-03 10:00:00', 17), 30);
check('a dated one-off freeze moves a guest too: already on 17 for a closed night, it goes to 30',
    $place([['id' => 'a1b2c3d4e5f6', 'pitch' => 17, 'from' => '2026-10-31', 'to' => '2026-11-02', 'note' => '', 'created' => '']], '2026-10-31 15:00:00', '2026-11-01 10:00:00', 17), 30);

foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($dir);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
