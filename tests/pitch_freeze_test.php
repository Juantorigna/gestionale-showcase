<?php
declare(strict_types=1);

// ============================================================
//  pitch_freeze_test.php — Command-line tests for pitch_freeze.php
//
//  Run from the repository root (no database needed):
//      php tests/pitch_freeze_test.php
//
//  Covers: validation, fail-closed loading, locked writes, expiry,
//  the half-open period rule, and the effect of a freeze on the allocator.
//  Expected pitches come from docs/testing_pitch_engine.md ("basics" and
//  "blocked" scenarios): an 8.0 m vehicle goes to 17, then 30, then 3.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_freeze.php';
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

/** Does $fn throw PitchFreezeException? */
function throwsFreeze(callable $fn): bool
{
    try {
        $fn();
    } catch (PitchFreezeException) {
        return true;
    }
    return false;
}

/** A valid entry; $over replaces fields. */
function entry(array $over = []): array
{
    return $over + [
        'id' => 'a1b2c3d4e5f6', 'pitch' => 12, 'from' => '2030-07-01', 'to' => '2030-07-05',
        'note' => 'Rossi', 'created' => '2030-06-20 09:15:00',
    ];
}

// Fresh scratch folder for the file tests.
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'freeze_test_' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . DIRECTORY_SEPARATOR . 'pitch_freezes.json';

// ── Validation ──
check('valid entry accepted', pitchFreezeValidate([entry()]), [entry()]);
check('forever (to = null) accepted', pitchFreezeValidate([entry(['to' => null])])[0]['to'], null);
check('unknown keys dropped', array_keys(pitchFreezeValidate([entry(['evil' => 1])])[0]),
    ['id', 'pitch', 'from', 'to', 'note', 'created']);
check('pitch 0 rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['pitch' => 0])])), true);
check('pitch 50 rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['pitch' => 50])])), true);
check('pitch as text rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['pitch' => '12'])])), true);
check('impossible date rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['from' => '2030-02-31'])])), true);
check('wrong date format rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['from' => '01/07/2030'])])), true);
check('to before from rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['to' => '2030-06-30'])])), true);
check('to equal to from rejected (empty period)', throwsFreeze(fn () => pitchFreezeValidate([entry(['to' => '2030-07-01'])])), true);
check('note too long rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['note' => str_repeat('x', 121)])])), true);
check('note of 120 accepted', mb_strlen(pitchFreezeValidate([entry(['note' => str_repeat('è', 120)])])[0]['note']), 120);
check('newline in note flattened', pitchFreezeValidate([entry(['note' => "a\nb\tc"])])[0]['note'], 'a b c');
check('bad id rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(['id' => 'XYZ'])])), true);
check('duplicate id rejected', throwsFreeze(fn () => pitchFreezeValidate([entry(), entry()])), true);
check('201 entries rejected', throwsFreeze(function () {
    $many = [];
    for ($i = 0; $i < 201; $i++) {
        $many[] = entry(['id' => sprintf('%012x', $i)]);
    }
    pitchFreezeValidate($many);
}), true);

// ── Loading: missing is fine, broken fails closed ──
check('missing file = no freezes', pitchFreezeLoad($file), []);
file_put_contents($file, '');
check('empty file = no freezes', pitchFreezeLoad($file), []);
file_put_contents($file, '{ not json');
check('corrupt JSON throws (fail closed)', throwsFreeze(fn () => pitchFreezeLoad($file)), true);
file_put_contents($file, '{"other": []}');
check('wrong shape throws', throwsFreeze(fn () => pitchFreezeLoad($file)), true);
file_put_contents($file, json_encode(['frozen' => [entry(['pitch' => 99])]]));
check('one bad entry makes the whole file throw', throwsFreeze(fn () => pitchFreezeLoad($file)), true);
unlink($file);

// ── Writing: add, then remove, under the lock ──
$saved = pitchFreezeMutate($file, fn (array $all): array => [...$all, entry()]);
check('add returns the saved list', $saved, [entry()]);
check('file now holds the entry', pitchFreezeLoad($file), [entry()]);
check('no temporary file left behind', file_exists($file . '.tmp'), false);

pitchFreezeMutate($file, fn (array $all): array => [...$all, entry(['id' => 'ffffffffffff', 'pitch' => 31, 'to' => null])]);
check('two entries stored', count(pitchFreezeLoad($file)), 2);

pitchFreezeMutate($file, fn (array $all): array => array_values(array_filter($all, fn ($e) => $e['id'] !== 'a1b2c3d4e5f6')));
check('remove by id', array_column(pitchFreezeLoad($file), 'id'), ['ffffffffffff']);

check('invalid result is refused', throwsFreeze(fn () => pitchFreezeMutate($file, fn (array $all): array => [...$all, entry(['pitch' => 0, 'id' => '111111111111'])])), true);
check('...and the file is unchanged', array_column(pitchFreezeLoad($file), 'id'), ['ffffffffffff']);

$before = file_get_contents($file);
file_put_contents($file, '{ broken');
check('a broken file is never overwritten', throwsFreeze(fn () => pitchFreezeMutate($file, fn (array $all): array => $all)), true);
check('...it is left as it was', file_get_contents($file), '{ broken');
file_put_contents($file, $before);

// ── Expiry (half-open: an entry ends at 00:00 of its `to` date) ──
$list = [entry(['to' => '2030-07-05']), entry(['id' => 'bbbbbbbbbbbb', 'to' => null])];
check('before the end both are active', count(pitchFreezeActive($list, '2030-07-04 23:59:59')), 2);
check('at 00:00 of `to` the dated one has expired', array_column(pitchFreezeActive($list, '2030-07-05 00:00:00'), 'id'), ['bbbbbbbbbbbb']);
check('forever never expires', count(pitchFreezeActive($list, '2099-01-01 00:00:00')), 1);

check('browser list flags expired entries', array_column(pitchFreezeForBrowser($list, '2030-07-05 00:00:00'), 'expired'), [true, false]);

// ── As fixed stays ──
check('entries become fixed stays, flagged as frozen', pitchFreezeAsFixedStays([entry(), entry(['id' => 'cccccccccccc', 'pitch' => 31, 'to' => null])], '2030-07-01', '2031-08-01'), [
    ['pitch' => 12, 'arrival' => '2030-07-01 00:00:00', 'departure' => '2030-07-05 00:00:00', 'power' => false, 'frozen' => true, 'recurring' => false],
    ['pitch' => 31, 'arrival' => '2030-07-01 00:00:00', 'departure' => null, 'power' => false, 'frozen' => true, 'recurring' => false],
]);

// ── Effect on the allocator ──
// One 8.0 m vehicle, 3 nights from 2030-07-03 14:00 (days offset 183 from 2030-01-01 would be tedious: use dates directly).
$vehicle = [[
    'id' => 1, 'group' => 'g', 'arrival' => '2030-07-03 14:00:00', 'departure' => '2030-07-06 10:00:00',
    'booked' => '2030-06-01', 'effective' => 80, 'power' => false,
]];
$pitchOf = function (array $freezes) use ($vehicle): ?int {
    $fixed = pitchFreezeAsFixedStays(pitchFreezeActive($freezes, '2030-07-01 08:00:00'), '2030-07-01', '2031-08-01');
    return (new PitchAllocator($fixed))->allocate($vehicle)[1]['pitch'];
};

check('no freeze: furthest 9 m pitch is 17', $pitchOf([]), 17);
check('17 frozen: next furthest is 30', $pitchOf([entry(['pitch' => 17, 'from' => '2030-07-02', 'to' => '2030-07-10'])]), 30);
check('17 and 30 frozen: rank 1 pitch 3', $pitchOf([
    entry(['pitch' => 17, 'from' => '2030-07-02', 'to' => '2030-07-10']),
    entry(['id' => 'dddddddddddd', 'pitch' => 30, 'to' => null, 'from' => '2030-07-01']),
]), 3);
check('freeze ending on arrival day does not block (turnover)', $pitchOf([entry(['pitch' => 17, 'from' => '2030-07-01', 'to' => '2030-07-03'])]), 17);
check('freeze starting the day after departure does not block', $pitchOf([entry(['pitch' => 17, 'from' => '2030-07-07', 'to' => '2030-07-09'])]), 17);
// A period starts at 00:00 of its first day, so a guest leaving at 10:00 that same day overlaps it.
check('freeze starting on the departure day blocks (starts at 00:00)', $pitchOf([entry(['pitch' => 17, 'from' => '2030-07-06', 'to' => '2030-07-09'])]), 30);

// ── A freeze EMPTIES the pitch: reservations on it leave (dated or "until removed"), and may come back after reactivation ──
// This repeats what engineLoad() does, without a database: the freezes become fixed stays, and the reservation is
// movable and carries the pitch it sits on as `current`. A freeze never holds it there.
$engineStyle = function (array $freezes, array $reservation, int $currentPitch): ?int {
    $fixed = pitchFreezeAsFixedStays(pitchFreezeActive($freezes, '2030-07-01 08:00:00'), '2030-07-01', '2031-08-01');
    $reservation['current'] = $currentPitch;
    return (new PitchAllocator($fixed))->allocate([$reservation])[$reservation['id']]['pitch'];
};
$on17forever = [entry(['pitch' => 17, 'from' => '2030-07-01', 'to' => null])];
// The manager's case: pitch 17 frozen for today and tomorrow (2030-07-03 and 07-04), a reservation for those nights sits on it.
$todayTomorrow = [entry(['pitch' => 17, 'from' => '2030-07-03', 'to' => '2030-07-05'])];
check('dated freeze (today and tomorrow): the reservation on 17 for those nights is moved (to 30)', $engineStyle($todayTomorrow, $vehicle[0], 17), 30);
check('dated freeze on another pitch: the reservation on 17 stays', $engineStyle([entry(['pitch' => 12, 'from' => '2030-07-03', 'to' => '2030-07-05'])], $vehicle[0], 17), 17);
check('dated freeze that ends on the arrival day: the reservation on 17 stays (turnover)', $engineStyle([entry(['pitch' => 17, 'from' => '2030-07-01', 'to' => '2030-07-03'])], $vehicle[0], 17), 17);
check('forever freeze: the reservation on 17 is moved (to the next furthest, 30)', $engineStyle($on17forever, $vehicle[0], 17), 30);
$farFuture = ['arrival' => '2040-03-03 14:00:00', 'departure' => '2040-03-06 10:00:00'] + $vehicle[0];
check('forever freeze: a reservation years ahead is moved too', $engineStyle($on17forever, $farFuture, 17), 30);
// Reactivation = the entry is gone, so the reservation is judged like any other ("stable": it moves only for a benefit).
// 14 is the street side of its column; the far pitches (3, 17, 30) are free again, so the stay is pulled to one of them.
check('reactivated: a reservation parked near the street moves to the freed far pitch', in_array($engineStyle([], $vehicle[0], 14), [3, 17, 30], true), true);
// 17 and 30 are both the far end of their column and there is no preference between columns: moving gains nothing, it stays.
check('reactivated: a reservation on an equally good pitch does not move back', $engineStyle([], $vehicle[0], 30), 30);
// A 5.5 m vehicle on pitch 7 gains nothing from the reactivated 9 m pitch 17 (a bigger pitch is a level up): it stays.
$short = ['effective' => 55] + $vehicle[0];
check('reactivated: a small vehicle does not move to a bigger pitch', $engineStyle([], $short, 7), 7);

// ── Pitches 45-49: no rule in the code, only the manager's permanent freezes ──
// A 5.5 m vehicle may use 47 (a 5.5 m pitch). Freeze every other pitch it can use: it must go to 47. Freeze 47 too: nowhere.
$small = [[
    'id' => 1, 'group' => 'g', 'arrival' => '2030-07-03 14:00:00', 'departure' => '2030-07-06 10:00:00',
    'booked' => '2030-06-01', 'effective' => 55, 'power' => false,
]];
$smallPitchOf = function (array $freezes) use ($small): ?int {
    $fixed = pitchFreezeAsFixedStays(pitchFreezeActive($freezes, '2030-07-01 08:00:00'), '2030-07-01', '2031-08-01');
    return (new PitchAllocator($fixed))->allocate($small)[1]['pitch'];
};
$foreverOn = fn (array $pitches): array => array_map(
    fn (int $i, int $p): array => entry(['id' => sprintf('0b%010x', $p), 'pitch' => $p, 'from' => '2030-06-01', 'to' => null]),
    array_keys($pitches), $pitches
);
$othersFor55 = [4, 7, 11, 13, 18, 20, 24, 26, 33, 37, 39, 42];
check('45-49 are ordinary pitches: with everything else frozen a 5.5 m vehicle is placed on 47', $smallPitchOf($foreverOn($othersFor55)), 47);
check('...and a permanent freeze on 47 is all it takes to keep it out (made in the panel, not in the code)', $smallPitchOf($foreverOn(array_merge($othersFor55, [47]))), null);

// ── Weekly repeat: validation ──
// 2030-07-07 is a Sunday. Sunday 08:30-14:15 on pitch 12, from 1 July until removed.
$sunday = ['days' => [7], 'start' => '08:30', 'end' => '14:15'];
$weekly = fn (array $over = []): array => entry($over + ['to' => null, 'repeat' => $sunday]);   // the test's own fields win over these defaults
check('weekly entry accepted and kept', pitchFreezeValidate([$weekly()])[0]['repeat'], $sunday);
check('an entry without repeat has no repeat key (files from before stay valid)', array_key_exists('repeat', pitchFreezeValidate([entry()])[0]), false);
check('repeat null is the same as no repeat', array_key_exists('repeat', pitchFreezeValidate([entry(['repeat' => null])])[0]), false);
check('weekdays are sorted and de-duplicated', pitchFreezeValidate([$weekly(['repeat' => ['days' => [7, 6, 7], 'start' => null, 'end' => null]])])[0]['repeat']['days'], [6, 7]);
check('no hours = the whole day', pitchFreezeValidate([$weekly(['repeat' => ['days' => [3], 'start' => null, 'end' => null]])])[0]['repeat'], ['days' => [3], 'start' => null, 'end' => null]);
foreach ([
    'empty weekday list'      => ['days' => [], 'start' => null, 'end' => null],
    'weekday 0'               => ['days' => [0], 'start' => null, 'end' => null],
    'weekday 8'               => ['days' => [8], 'start' => null, 'end' => null],
    'weekday as text'         => ['days' => ['7'], 'start' => null, 'end' => null],
    'start without end'       => ['days' => [7], 'start' => '08:30', 'end' => null],
    'end before start'        => ['days' => [7], 'start' => '14:15', 'end' => '08:30'],
    'end equal to start'      => ['days' => [7], 'start' => '08:30', 'end' => '08:30'],
    'time 24:00'              => ['days' => [7], 'start' => '08:30', 'end' => '24:00'],
    'time 8:30 (no zero)'     => ['days' => [7], 'start' => '8:30', 'end' => '14:15'],
    'not an object'           => 'every sunday',
] as $label => $badRepeat) {
    check("repeat refused: {$label}", throwsFreeze(fn () => pitchFreezeValidate([$weekly(['repeat' => $badRepeat])])), true);
}

// ── Weekly repeat: windows ──
$win = fn (array $entries, string $a, string $b): array => array_map(fn (array $w): array => [$w['start'], $w['end']], pitchFreezeWindows($entries, $a, $b));
check('every Sunday 08:30-14:15 over three weeks',
    $win([$weekly(['from' => '2030-07-01'])], '2030-07-01', '2030-07-22'),
    [['2030-07-07 08:30:00', '2030-07-07 14:15:00'], ['2030-07-14 08:30:00', '2030-07-14 14:15:00'], ['2030-07-21 08:30:00', '2030-07-21 14:15:00']]);
check('the range is half-open: a Sunday at the end is left out', count($win([$weekly(['from' => '2030-07-01'])], '2030-07-01', '2030-07-21')), 2);
check('nothing before the entry starts',
    $win([$weekly(['from' => '2030-07-10'])], '2030-07-01', '2030-07-22'),
    [['2030-07-14 08:30:00', '2030-07-14 14:15:00'], ['2030-07-21 08:30:00', '2030-07-21 14:15:00']]);
check('nothing from its own end date on (exclusive)',
    $win([$weekly(['from' => '2030-07-01', 'to' => '2030-07-14'])], '2030-07-01', '2030-08-01'),
    [['2030-07-07 08:30:00', '2030-07-07 14:15:00']]);
check('whole day: Saturday and Sunday, each from 00:00 to 00:00 of the next day',
    $win([$weekly(['from' => '2030-07-01', 'repeat' => ['days' => [6, 7], 'start' => null, 'end' => null]])], '2030-07-01', '2030-07-10'),
    [['2030-07-06 00:00:00', '2030-07-07 00:00:00'], ['2030-07-07 00:00:00', '2030-07-08 00:00:00']]);
check('a one-off entry is one window, whatever the range',
    $win([entry(['from' => '2030-07-01', 'to' => '2030-07-05'])], '2031-01-01', '2031-02-01'),
    [['2030-07-01 00:00:00', '2030-07-05 00:00:00']]);
check('a one-off entry without end is open-ended', $win([entry(['to' => null])], '2030-07-01', '2030-08-01'), [['2030-07-01 00:00:00', null]]);
check('windows keep pitch and id', array_map(fn (array $w): array => [$w['pitch'], $w['id'], $w['recurring']], pitchFreezeWindows([$weekly(['from' => '2030-07-01'])], '2030-07-01', '2030-07-08')), [[12, 'a1b2c3d4e5f6', true]]);

// ── Weekly repeat: effect on the allocator ──
// Sunday 2030-07-07 08:30-14:15 closed on the two furthest 9 m pitches (17 and 30). The vehicle sleeps Saturday night.
$sundayClosed = fn (array $pitches): array => array_map(fn (int $i, int $p): array => $weekly(['id' => sprintf('%012x', $i + 1), 'pitch' => $p, 'from' => '2030-07-01']), array_keys($pitches), $pitches);
$stayAt = function (array $freezes, string $arrival, string $departure) use ($vehicle): ?int {
    $fixed = pitchFreezeAsFixedStays(pitchFreezeActive($freezes, '2030-07-01 08:00:00'), '2030-07-01', '2031-08-01');
    $v = [['arrival' => $arrival, 'departure' => $departure] + $vehicle[0]];
    return (new PitchAllocator($fixed))->allocate($v)[1]['pitch'];
};
check('Saturday night into Sunday 10:00 cannot use a pitch closed on Sunday morning', $stayAt($sundayClosed([17, 30]), '2030-07-06 15:00:00', '2030-07-07 10:00:00'), 3);
check('arriving Sunday at 14:15 (the moment it reopens) can use it', $stayAt($sundayClosed([17, 30]), '2030-07-07 14:15:00', '2030-07-09 10:00:00'), 17);
check('arriving Sunday at 14:14 cannot', $stayAt($sundayClosed([17, 30]), '2030-07-07 14:14:00', '2030-07-09 10:00:00'), 3);
check('leaving Sunday at 08:30 sharp can use it (the window starts then)', $stayAt($sundayClosed([17, 30]), '2030-07-05 15:00:00', '2030-07-07 08:30:00'), 17);
check('a stay on another day of the week is not affected', $stayAt($sundayClosed([17, 30]), '2030-07-08 15:00:00', '2030-07-10 10:00:00'), 17);

// ── Why did it fail? Cause codes (for the log and for tests; the screen shows one generic sentence) ──
$causeOf = function (callable $fn): ?int {
    try {
        $fn();
    } catch (PitchFreezeException $e) {
        return $e->getCode();
    }
    return null;
};
$keep = fn (array $all): array => $all;

// A plain file where the folder should be: the folder can be neither created nor used (a permissions-like failure).
$plain = $dir . DIRECTORY_SEPARATOR . 'plain.txt';
file_put_contents($plain, 'x');
check('folder missing and cannot be created -> MISSING', $causeOf(fn () => pitchFreezeMutate($plain . DIRECTORY_SEPARATOR . 'pitch_freezes.json', $keep)), PitchFreezeException::MISSING);
check('PHP says "Permission denied" -> DENIED', pitchFreezeStorageCause(['message' => 'fopen(x): Failed to open stream: Permission denied']), PitchFreezeException::DENIED);
check('PHP says "Access is denied" (Windows rename) -> DENIED', pitchFreezeStorageCause(['message' => 'rename(a,b): Access is denied (code: 5)']), PitchFreezeException::DENIED);
check('PHP says "No such file or directory" -> MISSING', pitchFreezeStorageCause(['message' => 'fopen(x): Failed to open stream: No such file or directory']), PitchFreezeException::MISSING);
check('any other PHP text, or none -> STORAGE', [pitchFreezeStorageCause(['message' => 'disk full']), pitchFreezeStorageCause(null)], [PitchFreezeException::STORAGE, PitchFreezeException::STORAGE]);

$brokenFile = $dir . DIRECTORY_SEPARATOR . 'broken.json';
file_put_contents($brokenFile, '{ not json');
check('file is not JSON -> FILE', $causeOf(fn () => pitchFreezeLoad($brokenFile)), PitchFreezeException::FILE);
file_put_contents($brokenFile, '{"other": []}');
check('file has the wrong shape -> FILE', $causeOf(fn () => pitchFreezeLoad($brokenFile)), PitchFreezeException::FILE);

$many = [];
for ($i = 0; $i <= PITCH_FREEZE_MAX_ENTRIES; $i++) {
    $many[] = entry(['id' => sprintf('%012x', $i)]);
}
check('201 entries -> TOO_MANY', $causeOf(fn () => pitchFreezeValidate($many)), PitchFreezeException::TOO_MANY);
check('an invalid field has no special cause (code 0)', $causeOf(fn () => pitchFreezeValidate([entry(['pitch' => 99])])), 0);


// ── Cleanup ──
foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    unlink($f);
}
rmdir($dir);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
