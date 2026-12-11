<?php
declare(strict_types=1);

// ============================================================
//  pitch_availability_test.php — Command-line tests for pitch_availability.php
//
//  Run from the repository root (no database needed):
//      php tests/pitch_availability_test.php
//
//  Every expected value below was worked out by hand from the bucket table
//  printed by availabilityBuckets() (see docs/auto_piazzola_rules.md, R6). The declared length is final (R1), so a
//  bucket is the set of form lengths that fit exactly the same pitches:
//      5.0-5.4 m : own 7 11 24 33 37 42 (5.5 m)       ; overflow 4 13 18 20 26 39 (6 m + general)
//      5.6-6.0 m : own 18 20 (6 m)                    ; overflow 4 6 8 13 21 22 26 32 34 39
//      6.2-6.4 m : own 4 6 8 21 22 32 34 (6.5/6.8)    ; overflow 10 13 23 26 35 36 39 (7 m)
//      6.6-6.8 m : own 21 34 (6.8 m)                  ; overflow 10 13 23 26 35 36 39
//      7.0 m     : own 10 13 23 26 35 36 39 (7 m)     ; overflow 5 9 12 19 25 31 38 40 41 43 (7.5 m)
//  (pitch 10 is a 7 m pitch since 26/11/2026, as on the map)
//      7.2-7.4 m : own 5 9 12 19 25 31 38 40 41 43    ; overflow the eleven 9 m pitches (the manager's exception for 7.2/7.4 m only)
//      7.6-8.0 m : own 1 2 3 14 15 16 17 27 28 29 30  ; overflow none
//  Blocked when no own pitch is free AND at most one overflow pitch is free.
//
//  Pitches 45-49 have no rule in the code. The manager closes them with permanent freezes, which the engine turns into
//  the `closed` list (availabilityClosedPitches) so they are not part of any pool. OWN_PITCHES stands for that list:
//  the tests below run "as in production", with 45-49 closed. A few tests show what happens without it.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_availability.php';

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

/** Pitches 45-49, closed for good by the manager's permanent freezes. */
const OWN_PITCHES = [45, 46, 47, 48, 49];

/** availabilityFromStays() as the engine calls it: with the manager's closed pitches left out of the pools. */
function fromStays(array $stays, string $today, ?string $receptionEnd, mixed ...$rest): array
{
    return availabilityFromStays($stays, $today, $receptionEnd, ...$rest, closed: OWN_PITCHES);
}

/** One stay per pitch for the given nights: arrives $from at 14:00, leaves $to at 10:00. */
function stays(array $pitches, string $from, string $to): array
{
    return array_map(fn (int $p): array => ['pitch' => $p, 'arrival' => "$from 14:00:00", 'departure' => "$to 10:00:00"], $pitches);
}

const TODAY = '2030-07-01';
const OWN_55 = [7, 11, 24, 33, 37, 42];
const SIX_M   = [18, 20];
const GENERAL = [4, 13, 26, 39];
const NINE_M = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];
const SEVEN_M = [10, 13, 23, 26, 35, 36, 39];
const SEVEN_HALF = [5, 9, 12, 19, 25, 31, 38, 40, 41, 43];   // 7.5 m pitches a 7.0 m vehicle may use (44 is protected)
const MIDDLE_OWN = [4, 6, 8, 21, 22, 32, 34];                // 6.5 m + 6.8 m pitches

// ── Buckets ──
$buckets = availabilityBuckets(OWN_PITCHES);
check('seven buckets', count($buckets), 7);
$expectedBuckets = [
    [['5.0', '5.2', '5.4'], OWN_55, [4, 13, 18, 20, 26, 39]],
    [['5.6', '5.8', '6.0'], SIX_M, [4, 6, 8, 13, 21, 22, 26, 32, 34, 39]],
    [['6.2', '6.4'], MIDDLE_OWN, SEVEN_M],
    [['6.6', '6.8'], [21, 34], SEVEN_M],
    [['7.0'], SEVEN_M, SEVEN_HALF],
    [['7.2', '7.4'], SEVEN_HALF, NINE_M],   // the manager's exception: 7.2 and 7.4 m may use the 9 m pitches when the 7.5 m ones are full
    [['7.6', '7.8', '8.0'], NINE_M, []],
];
foreach ($expectedBuckets as $i => [$lengths, $own, $overflow]) {
    check("bucket $i lengths", $buckets[$i]['lengths'], $lengths);
    check("bucket $i own and overflow pitches", [$buckets[$i]['own'], $buckets[$i]['overflow']], [$own, $overflow]);
}
check('no bucket is a shared pool any more (the ends follow the ladder too)', array_filter($buckets, fn ($b) => !empty($b['pool'])), []);
check('closed pitches 45-49 are in no bucket', array_intersect(array_merge(...array_map(fn ($b) => array_merge($b['own'], $b['overflow']), $buckets)), OWN_PITCHES), []);
$openBuckets = availabilityBuckets();
check('without the closed list 45-49 are ordinary pitches (47 is a 5.5 m one: it joins the 5.0-5.4 m own pitches)', in_array(47, $openBuckets[0]['own'], true), true);
check('pitches closed for one list do not leak into the cached result of another', [in_array(47, availabilityBuckets(OWN_PITCHES)[0]['own'], true), in_array(47, availabilityBuckets()[0]['own'], true)], [false, true]);

// ── Which pitches are closed for good? Only a permanent one-off freeze already in force ──
$frozenStay = fn (int $pitch, string $arrival, ?string $departure, bool $recurring = false): array =>
    ['pitch' => $pitch, 'arrival' => $arrival, 'departure' => $departure, 'power' => false, 'frozen' => true, 'recurring' => $recurring];
check('permanent freeze in force: closed for good',
    availabilityClosedPitches([$frozenStay(47, '2030-06-01 00:00:00', null)], '2030-07-01'), [47]);
check('freeze that ends: not closed for good', availabilityClosedPitches([$frozenStay(47, '2030-06-01 00:00:00', '2030-08-01 00:00:00')], '2030-07-01'), []);
check('permanent freeze that starts later: not closed yet', availabilityClosedPitches([$frozenStay(47, '2030-07-02 00:00:00', null)], '2030-07-01'), []);
check('weekly freeze: not closed for good', availabilityClosedPitches([$frozenStay(47, '2030-06-01 08:30:00', null, true)], '2030-07-01'), []);
check('several pitches come out sorted and unique',
    availabilityClosedPitches([$frozenStay(49, '2030-06-01 00:00:00', null), $frozenStay(45, '2030-06-01 00:00:00', null), $frozenStay(45, '2030-06-01 00:00:00', null)], '2030-07-01'), [45, 49]);

// ── Nights: a guest leaving on N does not occupy night N ──
$occ = availabilityOccupancy(stays([7], '2030-07-09', '2030-07-11'), TODAY, 20);
check('night of arrival is occupied', isset($occ['2030-07-09'][7]), true);
check('middle night is occupied', isset($occ['2030-07-10'][7]), true);
check('night of departure is free', isset($occ['2030-07-11'][7]), false);
check('night before arrival is free', isset($occ['2030-07-08'][7]), false);

$open = availabilityOccupancy([['pitch' => 7, 'arrival' => '2030-07-05 10:00:00', 'departure' => null]], TODAY, 20);
check('open-ended stay occupies the last night of the horizon', isset($open['2030-07-20'][7]), true);
check('open-ended stay does not occupy before arrival', isset($open['2030-07-04'][7]), false);

$past = availabilityOccupancy(stays([7], '2030-06-20', '2030-06-25'), TODAY, 20);
check('a stay already over occupies nothing', array_sum(array_map('count', $past)), 0);

// ── Nothing happens when the campsite is empty ──
check('empty campsite: nothing blocked',
    fromStays([], TODAY, '19:30'), ['arrivalDisabledDates' => [], 'lengthRestrictions' => []]);

/** Blocked lengths (as a sorted list) for stays on the night of 10/07 on the given pitches. */
$blockedOn = function (array $pitches): array {
    $lengths = array_column(fromStays(stays($pitches, '2030-07-10', '2030-07-11'), TODAY, '19:30')['lengthRestrictions'], 'length');
    sort($lengths);

    return $lengths;
};

// ── The manager's example: 5 m is blocked when every 5.5 m pitch is full AND only one 6 m pitch is left ──
// Own = the six 5.5 m pitches. Overflow = 18 20 (6 m) + 4 13 26 39 (general). One overflow pitch free (20) = blocked.
$oneLeft = array_merge(OWN_55, [18], GENERAL);   // free overflow: pitch 20 only
$result = fromStays(stays($oneLeft, '2030-07-10', '2030-07-11'), TODAY, '19:30', AVAILABILITY_HORIZON_NIGHTS, false);   // whole-day mode, stated explicitly
check('the example: all 5.5 m taken, one 6 m pitch left, general taken: 5.0 to 5.4 m blocked for that whole day (whole-day mode: no time window)',
    $result['lengthRestrictions'],
    array_map(fn (string $l): array => ['startDate' => '10/07/2030', 'endDate' => '10/07/2030', 'length' => $l], ['5.0', '5.2', '5.4']));
$resultNight = fromStays(stays($oneLeft, '2030-07-10', '2030-07-11'), TODAY, '19:30', AVAILABILITY_HORIZON_NIGHTS, true);
check('night-only mode: the same entries carry the window 19:31-23:59',
    $resultNight['lengthRestrictions'],
    array_map(fn (string $l): array => ['startDate' => '10/07/2030', 'endDate' => '10/07/2030', 'length' => $l, 'startTime' => '19:31', 'endTime' => '23:59'], ['5.0', '5.2', '5.4']));
check('the default is night-only (manager\'s decision of 29/11/2026): a guest who only leaves on a blocked day is accepted', AVAILABILITY_NIGHT_ONLY, true);
check('...and the engine\'s default output is the night-only one', fromStays(stays($oneLeft, '2030-07-10', '2030-07-11'), TODAY, '19:30')['lengthRestrictions'], $resultNight['lengthRestrictions']);
check('a partly blocked night does not disable the whole date', $result['arrivalDisabledDates'], []);
check('5.6 m and up are not blocked: the 6 m pitch 20 is their own pitch', $blockedOn($oneLeft), ['5.0', '5.2', '5.4']);

check('two overflow pitches left (20 and 39): 5.0 to 5.4 m stay open', $blockedOn(array_merge(OWN_55, [18, 4, 13, 26])), []);
check('no overflow pitch left: still blocked', $blockedOn(array_merge(OWN_55, SIX_M, GENERAL)), ['5.0', '5.2', '5.4']);
// Manager's rule of 29/11/2026, condition 2: the pitches above all taken AND just ONE own pitch left -> blocked (the last own pitch is kept back).
check('one 5.5 m pitch left, nothing above it free: blocked (the last own pitch is kept back)', $blockedOn(array_merge(array_diff(OWN_55, [42]), SIX_M, GENERAL)), ['5.0', '5.2', '5.4']);
check('one 5.5 m pitch left but ONE pitch above free (the 6 m pitch 18): open (condition 2 needs all of them taken)', $blockedOn(array_merge(array_diff(OWN_55, [42]), [20], GENERAL)), []);
check('two 5.5 m pitches left, nothing above free: open (only the LAST own pitch is kept back)', $blockedOn(array_merge(array_diff(OWN_55, [42, 37]), SIX_M, GENERAL)), []);
check('a general pitch free counts as capacity: 5.5 m and 6 m full, 13 and 39 free -> open',
    $blockedOn(array_merge(OWN_55, SIX_M, [4, 26])), []);

// ── Consecutive nights become ONE entry per length; a gap splits them ──
$run = array_merge(stays($oneLeft, '2030-07-10', '2030-07-12'));
$entries = fromStays($run, TODAY, '19:30')['lengthRestrictions'];
check('two consecutive nights: one entry per length', count($entries), 3);
check('the entry spans both nights', [$entries[0]['startDate'], $entries[0]['endDate']], ['10/07/2030', '11/07/2030']);

$gap = array_merge(stays($oneLeft, '2030-07-10', '2030-07-11'), stays($oneLeft, '2030-07-12', '2030-07-13'));
$entries = fromStays($gap, TODAY, '19:30')['lengthRestrictions'];
check('nights 10 and 12 (11 free): two entries per length', count($entries), 6);

// ── The middle of the ladder: the length is the declared one, so 6.6 and 6.8 m need a 6.8 m pitch ──
// 6.2-6.4 m: own = the seven 6.5 / 6.8 m pitches, overflow = the seven 7 m pitches.
check('6.2 to 6.4 m: own full and one 7 m pitch left: blocked (6.6-6.8 m too: they look at the same 7 m pitches)',
    $blockedOn(array_merge(MIDDLE_OWN, [10, 13, 23, 26, 35, 36])), ['6.2', '6.4', '6.6', '6.8']);
check('6.2 to 6.4 m: own full and two 7 m pitches left: open', $blockedOn(array_merge(MIDDLE_OWN, [10, 13, 23, 26, 35])), []);
check('6.6 to 6.8 m: only the 6.8 m pitches 21 and 34 are own (6.5 m is too short), so with the 6.5 m ones free 6.2-6.4 m stays open',
    $blockedOn([21, 34, 10, 13, 23, 26, 35, 36]), ['6.6', '6.8']);
check('6.2 to 6.8 m: one own pitch (34) left, every 7 m pitch taken: blocked (the last own pitch is kept back; 6.6-6.8 m own it too)',
    $blockedOn(array_merge(array_diff(MIDDLE_OWN, [34]), SEVEN_M)), ['6.2', '6.4', '6.6', '6.8']);
check('6.2 to 6.8 m: one own pitch (34) left and ONE 7 m pitch free: open',
    $blockedOn(array_merge(array_diff(MIDDLE_OWN, [34]), array_diff(SEVEN_M, [10]))), []);

// ── 7.0 m: the 7 m pitches are its OWN pitches (it is no longer rounded up to 7.5 m) ──
check('7.0 m: all 7 m pitches taken but plenty of 7.5 m free: NOT blocked (the old rounding blocked it)', $blockedOn(SEVEN_M), []);
check('7.0 m: all 7 m pitches taken, two 7.5 m free: open', $blockedOn(array_merge(SEVEN_M, array_slice(SEVEN_HALF, 0, 8))), []);
check('7.0 m: all 7 m pitches taken, ONE 7.5 m left: blocked (manager: "block 7 m when all but one 7.5 m are busy")',
    $blockedOn(array_merge(SEVEN_M, array_slice(SEVEN_HALF, 0, 9))), ['7.0']);
check('7.0 m: ONE 7 m pitch left and every 7.5 m pitch taken: blocked (the last own pitch is kept back; 7.2-7.4 m use the 9 m pitches then: open)', $blockedOn(array_merge(array_diff(SEVEN_M, [36]), SEVEN_HALF)), ['7.0']);
check('7.0 m: TWO 7 m pitches left and every 7.5 m pitch taken: open', $blockedOn(array_merge(array_diff(SEVEN_M, [36, 35]), SEVEN_HALF)), []);

// ── 7.2 to 7.4 m: own pitches are the ten 7.5 m ones; the 9 m pitches are their OVERFLOW (manager's exception), with a reserve of TWO ──
check('7.2 to 7.4 m: one 7.5 m pitch free: open', $blockedOn(array_slice(SEVEN_HALF, 0, 9)), []);
check('7.2 to 7.4 m: every 7.5 m pitch taken, all eleven 9 m free: open (the exception)', $blockedOn(SEVEN_HALF), []);
check('7.2 to 7.4 m: every 7.5 m pitch taken, THREE 9 m free: open', $blockedOn(array_merge(SEVEN_HALF, array_slice(NINE_M, 0, 8))), []);
check('7.2 to 7.4 m: every 7.5 m pitch taken, TWO 9 m free: blocked (the last two 9 m pitches are kept for 7.6 m and above)',
    $blockedOn(array_merge(SEVEN_HALF, array_slice(NINE_M, 0, 9))), ['7.2', '7.4']);
check('7.2 to 7.4 m: every 7.5 m pitch taken, ONE 9 m free: blocked (7.6 m and above too: the last 9 m pitch is kept back)',
    $blockedOn(array_merge(SEVEN_HALF, array_slice(NINE_M, 0, 10))), ['7.2', '7.4', '7.6', '7.8', '8.0']);
// The manager's case of 05/12/2026 (the map: one 7.5 m pitch, #25, free; every 9 m pitch taken or frozen).
check('7.2 to 7.4 m: ONE 7.5 m pitch free and no 9 m pitch free: blocked (the last own pitch is kept back once nothing above is free)',
    $blockedOn(array_merge(array_slice(SEVEN_HALF, 0, 9), NINE_M)), ['7.2', '7.4', '7.6', '7.8', '8.0']);
check('7.2 to 7.4 m: ONE 7.5 m pitch free and ONE 9 m pitch free: open (condition 2 needs the 9 m pitches all taken); 7.6 m and above blocked (the last 9 m)',
    $blockedOn(array_merge(array_slice(SEVEN_HALF, 0, 9), array_slice(NINE_M, 0, 10))), ['7.6', '7.8', '8.0']);
check('7.2 to 7.4 m: TWO 7.5 m pitches free and no 9 m pitch free: open (only the LAST own pitch is kept back)',
    $blockedOn(array_merge(array_slice(SEVEN_HALF, 0, 8), NINE_M)), ['7.6', '7.8', '8.0']);
check('the reserve is per bucket: 2 for 7.2-7.4 m, 1 for every other',
    array_map(fn (array $b): int => $b['reserve'], availabilityBuckets(OWN_PITCHES)), [1, 1, 1, 1, 1, 2, 1]);
check('7.2 to 7.4 m with the old reserve of one would have stayed open with two 9 m free: left = 0 own + (2 - 2) overflow = 0',
    availabilityLeft(0, 2, availabilityReserveFor(74)), 0);
check('7.2 to 7.4 m: every 7.5 m and 9 m pitch taken: blocked, with the 9 m class',
    $blockedOn(array_merge(SEVEN_HALF, NINE_M)), ['7.2', '7.4', '7.6', '7.8', '8.0']);
check('the exception is for 7.2 and 7.4 m only: 7.0 m never looks at the 9 m pitches (7 m taken, one 7.5 m free: blocked although 9 m are free)',
    $blockedOn(array_merge(SEVEN_M, array_slice(SEVEN_HALF, 0, 9))), ['7.0']);
check('...and 7.6 m and above are not helped by the 7.5 m pitches (9 m all taken, 7.5 m free: still blocked)',
    $blockedOn(NINE_M), ['7.6', '7.8', '8.0']);

// ── The 9 m class (7.6 to 8.0 m): no pitch above it, blocked when ONE own pitch is left, and when none is ──
check('all eleven 9 m pitches taken: 7.6 7.8 8.0 blocked, and nothing else', $blockedOn(NINE_M), ['7.6', '7.8', '8.0']);
check('ten 9 m pitches taken, one free: blocked (nothing above it, so the last 9 m pitch is kept back)', $blockedOn(array_slice(NINE_M, 0, 10)), ['7.6', '7.8', '8.0']);
check('nine 9 m pitches taken, two free: open', $blockedOn(array_slice(NINE_M, 0, 9)), []);

// ── Whole campsite full: the date is disabled and no length entries are written ──
$everything = stays(array_diff(range(1, 44), []), '2030-07-10', '2030-07-11');
$full = fromStays($everything, TODAY, '19:30');
check('every pitch taken: the date is disabled', $full['arrivalDisabledDates'], ['10/07/2030']);
check('every pitch taken: no per-length entries for that night', $full['lengthRestrictions'], []);

// ── Unknown pitches change nothing; 45-49 close only through the closed list ──
check('a stay on an unknown pitch changes nothing', fromStays(stays([99], '2030-07-10', '2030-07-11'), TODAY, '19:30'),
    ['arrivalDisabledDates' => [], 'lengthRestrictions' => []]);
check('stays on closed pitches 45-49 change nothing (they are in no pool)', fromStays(stays(OWN_PITCHES, '2030-07-10', '2030-07-11'), TODAY, '19:30'),
    ['arrivalDisabledDates' => [], 'lengthRestrictions' => []]);
check('WITHOUT the closed list pitches 1-44 taken do not fill the campsite (45-49 would still be free): the freeze is what closes them',
    availabilityFromStays(stays(range(1, 44), '2030-07-10', '2030-07-11'), TODAY, '19:30')['arrivalDisabledDates'], []);

// ── Time window ──
check('window starts one minute after reception closes', availabilityNightWindow('19:30'), ['19:31', '23:59']);
check('reception closing at 23:58 leaves no window', availabilityNightWindow('23:58'), null);
check('reception closing at 23:59 leaves no window', availabilityNightWindow('23:59'), null);
check('unknown reception end: no window', availabilityNightWindow(null), null);
check('window crosses the hour', availabilityNightWindow('19:59'), ['20:00', '23:59']);
$whole = fromStays(stays($oneLeft, '2030-07-10', '2030-07-11'), TODAY, null, AVAILABILITY_HORIZON_NIGHTS, true)['lengthRestrictions'];
check('night-only mode without a known closing time: no times', isset($whole[0]['startTime']), false);
$default = fromStays(stays($oneLeft, '2030-07-10', '2030-07-11'), TODAY, '19:30', AVAILABILITY_HORIZON_NIGHTS, false)['lengthRestrictions'];
check('whole-day mode never adds times, whatever the closing time', isset($default[0]['startTime']), false);

// ── What the form does with the entry (the form's own overlap test, re-implemented) ──
// guestFrom < endTime && guestUntil > startTime on each day of the overlap.
$blocksStay = function (array $entry, string $arrDay, string $arrTime, string $depDay, string $depTime): bool {
    $day = fn (string $dmy): string => substr($dmy, 6) . '-' . substr($dmy, 3, 2) . '-' . substr($dmy, 0, 2);
    $start = $day($entry['startDate']);
    $end   = $day($entry['endDate']);
    if (!isset($entry['startTime'])) {   // no window: any stay touching one of the dates is blocked
        return max($start, $arrDay) <= min($end, $depDay);
    }
    for ($d = new DateTimeImmutable(max($start, $arrDay)); $d->format('Y-m-d') <= min($end, $depDay); $d = $d->modify('+1 day')) {
        $key = $d->format('Y-m-d');
        $from  = $key === $arrDay ? $arrTime : '00:00';
        $until = $key === $depDay ? $depTime : '23:59';
        if ($from < $entry['endTime'] && $until > $entry['startTime']) {
            return true;
        }
    }
    return false;
};
$wholeDay = $result['lengthRestrictions'][0];   // 10/07, no window (whole-day mode)
check('whole-day: arriving on the blocked day is refused', $blocksStay($wholeDay, '2030-07-10', '14:00', '2030-07-12', '14:00'), true);
check('whole-day: sleeping through the blocked day is refused', $blocksStay($wholeDay, '2030-07-09', '14:00', '2030-07-11', '14:00'), true);
check('whole-day: leaving ON the blocked day is refused too', $blocksStay($wholeDay, '2030-07-08', '14:00', '2030-07-10', '14:00'), true);
check('whole-day: the day before and the day after are free', $blocksStay($wholeDay, '2030-07-08', '14:00', '2030-07-09', '14:00') || $blocksStay($wholeDay, '2030-07-11', '14:00', '2030-07-13', '14:00'), false);

$entry = $resultNight['lengthRestrictions'][0];   // night of 10/07, window 19:31-23:59
check('form: arriving on the full night is refused', $blocksStay($entry, '2030-07-10', '14:00', '2030-07-12', '14:00'), true);
check('form: sleeping through the full night is refused', $blocksStay($entry, '2030-07-09', '14:00', '2030-07-11', '14:00'), true);
check('form: leaving ON the full date (night before only) is accepted', $blocksStay($entry, '2030-07-08', '14:00', '2030-07-10', '14:00'), false);
check('form: arriving the day after is accepted', $blocksStay($entry, '2030-07-11', '14:00', '2030-07-13', '14:00'), false);

// ============================================================
//  Arrival hours: FROM WHICH TIME of a day may anybody arrive?
//
//  The manager's example. Reception 09:15-19:15. On 30/10/2026 every pitch (1-44) is occupied and the
//  date is blocked. On 31/10 some guests leave, at different times; the others stay until 02/11 07:30.
//  Rule: a length opens at the first moment when one of its own pitches is empty, or more than one pitch of the
//  next size is (the night rule's test on the pitches empty at that moment). There is no 30 % share any more.
//      5.0-5.4 m: 12 -> 4     5.6-6.0 m: 13 -> 4     6.2-6.4 m: 14 -> 5     6.6-6.8 m: 8 -> 3
//      7.0 m: 16 -> 5         7.2-7.4 m: 10 -> 3     7.6-8.0 m: 11 -> 4
//  The result is the form's own arrivalTimeRestrictions: one list of allowed arrival times per date, the same
//  for every length, so the day starts when the FIRST open length class passes that test.
// ============================================================
echo PHP_EOL . '── Arrival hours ──' . PHP_EOL;

const RECEPTION_START = '09:15';
const RECEPTION_END   = '19:15';
const DAY_FULL        = '2026-10-30';
const DAY_HANDOVER    = '31/10/2026';

/** Pitches 1-44 occupied on 30/10. $leaving = [pitch => 'HH:MM'] departing on 31/10; everybody else stays to 02/11 07:30. */
function handoverStays(array $leaving, string $stayOverUntil = '2026-11-02 07:30:00'): array
{
    $stays = [];
    for ($pitch = 1; $pitch <= 44; $pitch++) {
        $departure = isset($leaving[$pitch]) ? "2026-10-31 {$leaving[$pitch]}:00" : $stayOverUntil;
        $stays[] = ['pitch' => $pitch, 'arrival' => '2026-10-28 14:00:00', 'departure' => $departure];
    }

    return $stays;
}

/** The engine's answer for the example, 5 nights from 30/10. */
function handoverResult(array $stays): array
{
    return fromStays($stays, DAY_FULL, RECEPTION_END, 5, false, RECEPTION_START);
}

/** The allowed arrival ranges of one date in the engine's answer: [['start' => .., 'end' => ..]] or null if unrestricted. */
function rangesOn(array $result, string $dmy): ?array
{
    return $result['arrivalTimeRestrictions'][$dmy] ?? null;
}

/** The time from which arrivals are accepted on one date, or null if the date has no restriction. */
function opensOn(array $result, string $dmy): ?string
{
    return rangesOn($result, $dmy)[0]['start'] ?? null;
}

/**
 * The time from which ONE length may arrive on a date, as the public form would apply it: the later of the date-wide arrival
 * range (every length) and the end of a timed length rule for that exact length. Null = no restriction that day.
 * (A length that is blocked all day is not answered here: use wholeDayBlocked().)
 */
function lengthOpensOn(array $result, string $length, string $dmy): ?string
{
    $iso   = fn (string $d): string => substr($d, 6) . substr($d, 3, 2) . substr($d, 0, 2);
    $opens = opensOn($result, $dmy);
    foreach ($result['lengthRestrictions'] as $e) {
        if ($e['length'] === $length && isset($e['startTime']) && $iso($e['startDate']) <= $iso($dmy) && $iso($e['endDate']) >= $iso($dmy)) {
            $opens = max($opens ?? '', $e['endTime']);
        }
    }

    return $opens;
}

/** Whole-day length entries (no times) of one length that cover a date ('DD/MM/YYYY'). */
function wholeDayBlocked(array $result, string $length, string $dmy): bool
{
    $iso = fn (string $d): string => substr($d, 6) . substr($d, 3, 2) . substr($d, 0, 2);
    foreach ($result['lengthRestrictions'] as $e) {
        if ($e['length'] === $length && !isset($e['startTime']) && $iso($e['startDate']) <= $iso($dmy) && $iso($e['endDate']) >= $iso($dmy)) {
            return true;
        }
    }

    return false;
}

/** The form's own test (checked in the booking form): is this arrival time inside one of the allowed ranges? */
$arrivalAllowed = function (?array $ranges, string $time): bool {
    if ($ranges === null || $ranges === []) {
        return true;   // no restriction
    }
    foreach ($ranges as $r) {
        if ($time >= $r['start'] && $time <= $r['end']) {
            return true;
        }
    }

    return false;
};

/** Per-bucket opening times and whole-day blocks of one night, straight from availabilityArrivalWindows(). */
function bucketsOn(array $stays, string $night = '2026-10-31'): array
{
    $occupancy = availabilityOccupancy($stays, DAY_FULL, 5);
    $result    = availabilityArrivalWindows($stays, $occupancy, availabilityBlockedNights($occupancy, closed: OWN_PITCHES), RECEPTION_START, RECEPTION_END, closed: OWN_PITCHES);

    return ['opens' => $result['windows'][$night] ?? [], 'blocked' => $result['blocked'][$night] ?? []];
}

// Hand-made timetable of 31/10. A length opens at the first moment at which the night rule's test passes on the empty pitches: an own pitch
// is empty and the last one is not all that is left (since 29/11/2026 the last own pitch is kept back when nothing above it is free).
// Here every length class gets its first empty own pitches at 16:15, and nothing earlier. The 7.5 m and 9 m classes have TWO, because
// the 9 m class has nothing above it and, when the 9 m pitches are not free (the "late" case below), neither does 7.2-7.4 m:
//   5.5 m: 11     6 m: 18     6.5/6.8 m: 8, 34     7 m: 23     7.5 m: 12, 19     9 m: 14, 15
const LEAVING_1615 = [11 => '16:15', 18 => '16:15', 8 => '16:15', 34 => '16:15', 23 => '16:15', 12 => '16:15', 19 => '16:15', 14 => '16:15', 15 => '16:15'];

$example = handoverResult(handoverStays(LEAVING_1615));
check('30/10: every pitch taken, the whole date is blocked', $example['arrivalDisabledDates'], ['30/10/2026']);
check('31/10: arrivals only from 16:15 to 19:15, one range for every length',
    $example['arrivalTimeRestrictions'], [DAY_HANDOVER => [['start' => '16:15', 'end' => '19:15']]]);
check('no length entries at all (no timed length rules are written)', $example['lengthRestrictions'], []);
check('1-2 Nov: the stay-overs leave at 07:30, before reception opens: no restriction', rangesOn($example, '01/11/2026') ?? rangesOn($example, '02/11/2026'), null);

// What the form does with the range (its test: the arrival time must lie inside one allowed range).
$day = rangesOn($example, DAY_HANDOVER);
check('form: arriving 31/10 at 09:15 is refused', $arrivalAllowed($day, '09:15'), false);
check('form: arriving 31/10 at 16:00 is refused', $arrivalAllowed($day, '16:00'), false);
check('form: arriving 31/10 at 16:14 is refused', $arrivalAllowed($day, '16:14'), false);
check('form: arriving 31/10 at 16:15 is accepted', $arrivalAllowed($day, '16:15'), true);
check('form: arriving 31/10 at 19:15 (closing) is accepted', $arrivalAllowed($day, '19:15'), true);
check('form: any other date has no range, so no restriction', $arrivalAllowed(rangesOn($example, '01/11/2026'), '09:15'), true);
// Unlike a timed length rule, this range looks only at the ARRIVAL date: passing through or departing is untouched.

// ── A successive run: the manager learns that space frees up earlier, the range follows ──
$earlier = LEAVING_1615;
foreach (array_keys(LEAVING_1615) as $pitch) {
    $earlier[$pitch] = '14:30';   // these seven announced a 14:30 departure instead of 16:15
}
check('same day, new departure times: arrivals from 14:30', opensOn(handoverResult(handoverStays($earlier)), DAY_HANDOVER), '14:30');
check('and back again if they change their mind', opensOn(handoverResult(handoverStays(LEAVING_1615)), DAY_HANDOVER), '16:15');

// ── Each length class has its own opening time; the day starts at the LAST open one ──
// Four 5.5 m pitches (7, 11, 24, 33) leave at 10:00 and four 9 m pitches (1, 2, 3, 14) at 12:00. Nothing else leaves.
// The pools of 5.6-6.0, 6.2-6.4, 6.6-6.8, 7.0 and 7.2-7.4 m hold none of them, so nothing there can empty: blocked for the whole day.
$earlyStays = handoverStays([7 => '10:00', 11 => '10:00', 24 => '10:00', 33 => '10:00', 1 => '12:00', 2 => '12:00', 3 => '12:00', 14 => '12:00']);
$early = bucketsOn($earlyStays);
check('5.0-5.4 m opens 10:00 (4 of 12 pitches empty); 7.6-8.0 m opens 12:00 (4 of 11); 7.2-7.4 m opens 12:00 too (no 7.5 m pitch empties, but 4 nine-metre ones do: the exception)',
    $early['opens'], [0 => '10:00', 5 => '12:00', 6 => '12:00']);
check('every other class (5.6-6.0, 6.2-6.4, 6.6-6.8, 7.0 m): none of its pitches empties -> blocked for the whole day', $early['blocked'], [1, 2, 3, 4]);
$earlyResult = handoverResult($earlyStays);
// Per-length hours: the date-wide range holds back only what EVERY length shares (the earliest opening, 10:00);
// a class that opens later waits for its own hour through a timed length rule, so 5.4 m is not held until 12:00.
check('date-wide range: from the EARLIEST opening, 10:00 (every open length waits at least that long)', opensOn($earlyResult, DAY_HANDOVER), '10:00');
check('5.4 m arrives from 10:00; 7.8 m (9 m class) from 12:00; 7.4 m from 12:00 as well (no 7.5 m pitch empties, the 9 m ones do) and is not blocked all day',
    [lengthOpensOn($earlyResult, '5.4', DAY_HANDOVER), lengthOpensOn($earlyResult, '7.8', DAY_HANDOVER), lengthOpensOn($earlyResult, '7.4', DAY_HANDOVER), wholeDayBlocked($earlyResult, '7.4', DAY_HANDOVER)],
    ['10:00', '12:00', '12:00', false]);
check('the timed rule runs from reception opening to the class opening, for the date only',
    array_values(array_filter($earlyResult['lengthRestrictions'], fn (array $e): bool => $e['length'] === '7.8' && isset($e['startTime']))),
    [['startDate' => DAY_HANDOVER, 'endDate' => DAY_HANDOVER, 'length' => '7.8', 'startTime' => RECEPTION_START, 'endTime' => '12:00']]);
check('and the blocked lengths are whole-day length entries without times',
    [wholeDayBlocked($earlyResult, '6.0', DAY_HANDOVER), wholeDayBlocked($earlyResult, '6.8', DAY_HANDOVER), wholeDayBlocked($earlyResult, '5.4', DAY_HANDOVER), wholeDayBlocked($earlyResult, '5.6', DAY_HANDOVER)], [true, true, false, true]);

// ── Rounding: up to the next quarter hour, seconds count ──
$round = fn (string $time): ?string => opensOn(handoverResult(handoverStays(array_replace(LEAVING_1615, array_fill_keys(array_keys(LEAVING_1615), $time)))), DAY_HANDOVER);
check('last departure 16:07 -> opens 16:15', $round('16:07'), '16:15');
check('last departure 16:15 -> opens 16:15', $round('16:15'), '16:15');
check('last departure 16:16 -> opens 16:30', $round('16:16'), '16:30');
check('availabilityMinutes: seconds round up', [availabilityMinutes('16:15:00'), availabilityMinutes('16:15:01'), availabilityMinutes('2026-10-31 16:15:00')], [975, 976, 975]);
check('availabilityMinutes: not a time', availabilityMinutes('late'), null);

// ── Pitches already empty when reception opens count from minute 0 ──
// Pitches 15, 16, 17 (9 m) and 18, 19, 20 left on 30/10 at 08:00. Three 9 m pitches are then empty all day: an OWN pitch of
// 7.6-8.0 m is empty at reception opening, so that class has no restriction (it used to open at 16:15). 30/10 is no longer full.
$sameDay = array_map(fn (array $st): array => $st['pitch'] >= 15 && $st['pitch'] <= 20 ? array_merge($st, ['departure' => '2026-10-30 08:00:00']) : $st,
    handoverStays(LEAVING_1615));
check('empty-since-morning pitches count: 7.6-8.0 m has an own pitch empty from the start: no window', bucketsOn($sameDay)['opens'][6] ?? null, null);
check('30/10 is not full any more: no disabled date', handoverResult($sameDay)['arrivalDisabledDates'], []);

check('an empty campsite: no block, no range', handoverResult([]), ['arrivalDisabledDates' => [], 'lengthRestrictions' => []]);

// ── Nine 5.4 m vehicles block nothing (the "almost 5.5 m" case) ──
// Nine 5.4 m vehicles on the six 5.5 m pitches + 18, 20, 4 for the night of 10/07: three overflow pitches
// (13, 26, 39) stay free and empty since the morning. Night 10/07 is not blocked and gets no range.
$almost = fromStays(stays(array_merge(OWN_55, [18, 20, 4]), '2030-07-10', '2030-07-11'), TODAY, '19:30', AVAILABILITY_HORIZON_NIGHTS, false, '09:15');
check('night rule keeps 5.0-5.4 m open on 10/07 and no arrival hours are added',
    [rangesOn($almost, '10/07/2030'), wholeDayBlocked($almost, '5.4', '10/07/2030')], [null, false]);
// 11/07: the nine guests leave at 10:00, but the general pitches 13, 26 and 39 are empty all day. Three pitches of the next
// size are empty from the start (more than one), so 5.0-5.4 m is not held back at all. Nothing else waits either.
check('11/07: three general pitches empty all day keep 5.4 m open: no range, no timed rule, 7.8 m unrestricted',
    [rangesOn($almost, '11/07/2030'), lengthOpensOn($almost, '5.4', '11/07/2030'), lengthOpensOn($almost, '7.8', '11/07/2030')], [null, null, null]);
// Now the three general pitches are taken as well (the 5.5 m pitches and 18, 20, 4 leave at 10:00): an own pitch (7, 11, ...) is empty
// from 10:00 and nothing else is, so 5.0-5.4 m opens at 10:00.
$nineLeave = array_merge(stays(array_merge(OWN_55, [18, 20, 4]), '2030-07-10', '2030-07-11'), stays([13, 26, 39], '2030-07-09', '2030-07-12'));
$almost2   = fromStays($nineLeave, TODAY, '19:30', AVAILABILITY_HORIZON_NIGHTS, false, '09:15');
check('11/07: general pitches busy, the nine leave at 10:00 -> 5.4 m arrives from 10:00, 7.8 m unrestricted',
    [lengthOpensOn($almost2, '5.4', '11/07/2030'), lengthOpensOn($almost2, '7.8', '11/07/2030')], ['10:00', null]);

// ── Reception closes before anyone leaves: the length is blocked for the whole day ──
$late = handoverResult(handoverStays(array_replace(LEAVING_1615, [1 => '20:00', 2 => '20:00', 3 => '20:00', 14 => '20:00', 15 => '20:00'])));   // the 9 m pitches that leave (five) all leave after 19:15
check('9 m pitches empty only after closing: 7.6-8.0 m blocked the whole day, not given a range',
    [wholeDayBlocked($late, '7.6', DAY_HANDOVER), wholeDayBlocked($late, '8.0', DAY_HANDOVER), wholeDayBlocked($late, '7.4', DAY_HANDOVER)], [true, true, false]);
check('every other class opens at 16:15 (its first own pitch empties then): one date-wide range from 16:15',
    [lengthOpensOn($late, '5.4', DAY_HANDOVER), lengthOpensOn($late, '6.8', DAY_HANDOVER), lengthOpensOn($late, '7.4', DAY_HANDOVER), opensOn($late, DAY_HANDOVER)],
    ['16:15', '16:15', '16:15', '16:15']);

// ── A length the night rule already blocked gets no window ──
$booked = array_merge(handoverStays(LEAVING_1615), array_map(
    fn (int $p): array => ['pitch' => $p, 'arrival' => '2026-10-31 17:00:00', 'departure' => '2026-11-02 07:30:00'],
    [1, 2, 3, 14]));   // four new reservations take the four 9 m pitches that empty on 31/10
$lateBooked = handoverResult($booked);
check('7.6-8.0 m: all eleven 9 m pitches booked that night -> whole-day block, not part of the range',
    [wholeDayBlocked($lateBooked, '7.8', DAY_HANDOVER), isset(bucketsOn($booked)['opens'][6])], [true, false]);
check('6.6-6.8 m: own pitch 34 empties at 16:15 -> opens at 16:15',
    bucketsOn($booked)['opens'][3] ?? null, '16:15');

// ── Share not reachable: the night rule's own test, on the pitches already empty ──
// Night of 10/07/2030, reception 09:15-19:30. The 5.0-5.4 m bucket has 12 pitches (6 own + 6 overflow).
// $setup = [pitch => departure time on 10/07, or null = empty all day]; every other pitch of the bucket stays to 12/07.
$fallback = function (array $setup): string {
    $pool = array_merge(OWN_55, [4, 13, 18, 20, 26, 39]);
    $list = [];
    foreach ($pool as $pitch) {
        if (array_key_exists($pitch, $setup)) {
            if ($setup[$pitch] !== null) {
                $list[] = ['pitch' => $pitch, 'arrival' => '2030-07-08 14:00:00', 'departure' => "2030-07-10 {$setup[$pitch]}:00"];
            }
        } else {
            $list[] = ['pitch' => $pitch, 'arrival' => '2030-07-08 14:00:00', 'departure' => '2030-07-12 07:30:00'];
        }
    }
    $result = fromStays($list, '2030-07-08', '19:30', 4, false, '09:15');   // nights 8, 9, 10, 11 July
    if (lengthOpensOn($result, '5.4', '10/07/2030') !== null) {
        return lengthOpensOn($result, '5.4', '10/07/2030');   // the 5.0-5.8 m pool is the only one that waits: a timed rule
    }

    return wholeDayBlocked($result, '5.4', '10/07/2030') ? 'blocked all day' : 'open all day';
};
check('7 empties at 16:15, 11 at 19:15, 13 is empty all day (3 free): opens as soon as an OWN pitch is empty -> 16:15 (pitch 7)',
    $fallback([7 => '16:15', 11 => '19:15', 13 => null]), '16:15');
check('no own pitch free; overflow 13 empty all day, 18 at 14:00, 20 at 17:00 (3 free): needs MORE than 1 empty overflow -> 14:00',
    $fallback([13 => null, 18 => '14:00', 20 => '17:00']), '14:00');
check('no own pitch free; two overflow free (13 all day, 18 at 14:00): the night rule keeps the bucket open, the second one is empty from 14:00',
    $fallback([13 => null, 18 => '14:00']), '14:00');
check('no own pitch free; ONE overflow free: the night rule blocks the bucket: no range, the whole day is blocked',
    $fallback([13 => null]), 'blocked all day');
check('an own pitch (7) empties at 10:00 while others come later: opens at 10:00 (no waiting for a share of the pool)',
    $fallback([7 => '10:00', 11 => '11:00', 13 => null, 18 => '15:30']), '10:00');

// ── There is no share of the pool any more: two own pitches empty are enough (ONE alone is the last one, kept back when nothing above is free) ──
$nineStays = handoverStays([1 => '10:00', 2 => '11:00', 3 => '12:00', 14 => '13:00', 15 => '14:00']);
check('9 m class: the first own pitch empties at 10:00 but is the last one: kept back; the second empties at 11:00 -> 7.6-8.0 m opens at 11:00 (before 29/11/2026: 10:00; before 26/11/2026: it waited for 4 of 11)',
    bucketsOn($nineStays)['opens'][6] ?? null, '11:00');

// ── The manager's case (06/12/2026): 7.0 m is held back only while its own pitches are busy ──
// Pool of 7.0 m: the 7 m pitches 10 13 23 26 35 36 39 (own) and the 7.5 m pitches 5 9 12 19 25 31 38 40 41 43 (next size).
// Every other pitch of the pool stays to 08/12. $free = empty all day; $leave = pitch => departure time on 06/12.
$sevenCase = function (array $free, array $leave): array {
    $stays = [];
    foreach ([10, 13, 23, 26, 35, 36, 39, 5, 9, 12, 19, 25, 31, 38, 40, 41, 43] as $pitch) {
        if (in_array($pitch, $free, true)) {
            continue;
        }
        $dep = isset($leave[$pitch]) ? "2026-12-06 {$leave[$pitch]}:00" : '2026-12-08 10:00:00';
        $stays[] = ['pitch' => $pitch, 'arrival' => '2026-12-03 14:00:00', 'departure' => $dep];
    }
    $auto = fromStays($stays, '2026-12-05', '19:15', 4, false, '08:30');

    return [wholeDayBlocked($auto, '7.0', '06/12/2026'), lengthOpensOn($auto, '7.0', '06/12/2026')];   // [blocked all day, arrives from]
};
check('06/12: 10, 36, 39 (7 m) and 25 (7.5 m) empty all day, two guests leave at 18:00: 7.0 m is NOT held back',
    $sevenCase([10, 36, 39, 25], [13 => '18:00', 35 => '18:00']), [false, null]);
check('06/12: only one 7 m pitch (39) empty all day and no 7.5 m pitch free: the last own pitch is kept back until a second one empties at 18:00',
    $sevenCase([39], [13 => '18:00']), [false, '18:00']);
check('06/12: all 7 m busy, only ONE 7.5 m pitch (25) free: 7.0 m blocked (the manager\'s rule)',
    $sevenCase([25], []), [true, null]);
check('06/12: all 7 m busy, TWO 7.5 m pitches (25, 31) free: 7.0 m open',
    $sevenCase([25, 31], []), [false, null]);
check('06/12: all 7 m busy until 18:00 (pitch 13 leaves then), one 7.5 m pitch free: 7.0 m waits for 18:00, when an own pitch is empty',
    $sevenCase([25], [13 => '18:00']), [false, '18:00']);

// ── Off switches ──
check('without the reception start the ranges are off (the old behaviour)',
    array_diff_key(fromStays(handoverStays(LEAVING_1615), DAY_FULL, RECEPTION_END, 5), ['lengthPools' => 1]),   // the pools have their own section below
    ['arrivalDisabledDates' => ['30/10/2026'], 'lengthRestrictions' => []]);
$occ = availabilityOccupancy(handoverStays(LEAVING_1615), DAY_FULL, 3);
check('reception start after its end is ignored',
    availabilityArrivalWindows(handoverStays(LEAVING_1615), $occ, availabilityBlockedNights($occ, closed: OWN_PITCHES), '19:15', '09:15', closed: OWN_PITCHES)['windows'], []);
check('an unreadable time is ignored',
    availabilityArrivalWindows(handoverStays(LEAVING_1615), $occ, availabilityBlockedNights($occ, closed: OWN_PITCHES), 'open', '19:15', closed: OWN_PITCHES)['windows'], []);

// ============================================================
//  The manager's own blocks: read by the engine, never changed
// ============================================================
echo PHP_EOL . '── Manager\'s blocks and deletions ──' . PHP_EOL;
require_once dirname(__DIR__) . '/app/includes/config_store.php';

/** The engine's answer for a handover day, told about the manager's settings. */
$withManual = fn (array $leaving, array $manual): array =>
    fromStays(handoverStays($leaving), DAY_FULL, RECEPTION_END, 5, false, RECEPTION_START, $manual);
/** What the public form would receive for a date: the manager's part merged with the engine's. */
$formSees = fn (array $manual, array $auto): array => configMerged($manual + ['auto' => $auto]);
$byHand = fn (string $from): array => ['arrivalTimeRestrictions' => [DAY_HANDOVER => [['start' => $from, 'end' => '19:15']]]];

// The same seven guests all leaving at one time: every length opens exactly then, so the engine's day starts at $time.
$leavingAt = fn (string $time): array => array_fill_keys(array_keys(LEAVING_1615), $time);
$allAt10   = array_fill_keys(range(1, 44), '10:00');

// ── Whole-date blocks ──
$r = $withManual(LEAVING_1615, ['arrivalDisabledDates' => ['30/10/2026']]);
check('the manager already disabled 30/10: the engine does not add it again', $r['arrivalDisabledDates'], []);
check('...and still computes the other day (31/10 from 16:15)', opensOn($r, DAY_HANDOVER), '16:15');
check('without the manager\'s block the engine writes it (control)', $withManual(LEAVING_1615, [])['arrivalDisabledDates'], ['30/10/2026']);
$r = $withManual(LEAVING_1615, ['arrivalDisabledDates' => ['31/10/2026']]);
check('the manager disabled 31/10 personally: no arrival hours are written for it', rangesOn($r, DAY_HANDOVER), null);

// ── Arrival hours: the engine adds its range only when it is stricter than the manager's ──
check('manager 12:00, engine could allow from 10:00: the engine writes NOTHING (the manager\'s is already stricter)',
    rangesOn($withManual($allAt10, $byHand('12:00')), DAY_HANDOVER), null);
check('control: without the manager\'s range the engine does write its 10:00', opensOn($withManual($allAt10, []), DAY_HANDOVER), '10:00');
check('manager 12:00, engine from exactly 12:00: nothing to add', rangesOn($withManual($leavingAt('12:00'), $byHand('12:00')), DAY_HANDOVER), null);

// The manager's case: the manager allows from 14:15; guests extend their stay and the space comes only from 16:00.
$manual = $byHand('14:15');
$auto = $withManual($leavingAt('16:00'), $manual);
check('manager 14:15, space only from 16:00: the engine writes its range 16:00-19:15', rangesOn($auto, DAY_HANDOVER), [['start' => '16:00', 'end' => '19:15']]);
check('the form receives 16:00-19:15: the allowed time moved FORWARD', $formSees($manual, $auto)['arrivalTimeRestrictions'][DAY_HANDOVER], [['start' => '16:00', 'end' => '19:15']]);
check('the manager\'s own 14:15 range is not in the engine\'s output (it is never edited)', $manual, $byHand('14:15'));
// The guests change their mind: space is back from 14:15, then even from 10:00.
$auto = $withManual($leavingAt('14:15'), $manual);
check('space back from 14:15: the engine\'s entry disappears by itself', rangesOn($auto, DAY_HANDOVER), null);
check('the form is back to THE MANAGER\'S 14:15-19:15', $formSees($manual, $auto)['arrivalTimeRestrictions'][DAY_HANDOVER], [['start' => '14:15', 'end' => '19:15']]);
$auto = $withManual($allAt10, $manual);
check('space from 10:00: still nothing written, the form never goes earlier than the manager\'s 14:15',
    [rangesOn($auto, DAY_HANDOVER), $formSees($manual, $auto)['arrivalTimeRestrictions'][DAY_HANDOVER]], [null, [['start' => '14:15', 'end' => '19:15']]]);
// Two ranges by hand: only the part the engine removes matters.
$twoRanges = ['arrivalTimeRestrictions' => [DAY_HANDOVER => [['start' => '09:15', 'end' => '12:00'], ['start' => '15:00', 'end' => '18:00']]]];
check('manager has two ranges, engine from 16:15 would cut the second: the engine writes its range',
    rangesOn($withManual(LEAVING_1615, $twoRanges), DAY_HANDOVER) !== null, true);
check('manager has two ranges, engine from 10:00 cuts nothing the manager allows... except 09:15-10:00: it does write',
    rangesOn($withManual($allAt10, $twoRanges), DAY_HANDOVER) !== null, true);

$goneEarly = fn (array $dismissed): array => ['autoDismissed' => $dismissed + ['dates' => [], 'hours' => [], 'lengths' => []]];
// ── The exception, from the engine's side: it takes the manager's range over and records the manager's original ──
$auto = $withManual($leavingAt('16:00'), $byHand('14:15'));
check('engine stricter: the manager\'s original is recorded next to the new range', $auto['arrivalFloors'], [DAY_HANDOVER => [['start' => '14:15', 'end' => '19:15']]]);
check('engine NOT stricter (space from 10:00): no record, nothing to take over', isset($withManual($allAt10, $byHand('14:15'))['arrivalFloors']), false);
check('nothing of the manager\'s on that date: a plain range, no record', isset($withManual($leavingAt('16:00'), [])['arrivalFloors']), false);
$disjoint = ['arrivalTimeRestrictions' => [DAY_HANDOVER => [['start' => '09:15', 'end' => '12:00']]]];
$auto = $withManual(LEAVING_1615, $disjoint);
check('the manager\'s range ends before the space comes at all: engine range written, the manager\'s is not taken over (the merged view disables the date)',
    [rangesOn($auto, DAY_HANDOVER), isset($auto['arrivalFloors'])], [[['start' => '16:15', 'end' => '19:15']], false]);
check('two ranges of the manager\'s, engine from 16:15: the part after 16:15 survives, both originals recorded',
    [rangesOn($withManual(LEAVING_1615, $twoRanges), DAY_HANDOVER), $withManual(LEAVING_1615, $twoRanges)['arrivalFloors'][DAY_HANDOVER]],
    [[['start' => '16:15', 'end' => '18:00']], $twoRanges['arrivalTimeRestrictions'][DAY_HANDOVER]]);

// Later runs: the manager has no range of their own any more (the engine took it); the record of the original is its floor.
$floors = [DAY_HANDOVER => [['start' => '14:15', 'end' => '19:15']]];
$later = fn (array $leaving, array $manual = [], array $record = null): array =>
    fromStays(handoverStays($leaving), DAY_FULL, RECEPTION_END, 5, false, RECEPTION_START, $manual, $record ?? $floors);
check('record 14:15, space only from 16:00: the entry follows to 16:00', rangesOn($later($leavingAt('16:00')), DAY_HANDOVER), [['start' => '16:00', 'end' => '19:15']]);
check('record 14:15, space back from 14:15: the entry returns to the original 14:15 and stays', rangesOn($later($leavingAt('14:15')), DAY_HANDOVER), [['start' => '14:15', 'end' => '19:15']]);
check('record 14:15, space from 10:00: still 14:15, never earlier', rangesOn($later($allAt10), DAY_HANDOVER), [['start' => '14:15', 'end' => '19:15']]);
check('...and the record is carried on to the next run', $later($allAt10)['arrivalFloors'], $floors);
check('record 14:15, engine has no restriction at all that day: the original still stands', rangesOn($later([]), DAY_HANDOVER), [['start' => '14:15', 'end' => '19:15']]);
check('the record of ANOTHER date changes nothing here', opensOn($later(LEAVING_1615, [], ['01/11/2026' => $floors[DAY_HANDOVER]]), DAY_HANDOVER), '16:15');
check('the manager deleted the automatic hours of that date: no entry and no record',
    [rangesOn($later($leavingAt('16:00'), $goneEarly(['hours' => [DAY_HANDOVER]])), DAY_HANDOVER), isset($later($leavingAt('16:00'), $goneEarly(['hours' => [DAY_HANDOVER]]))['arrivalFloors'])], [null, false]);
check('the manager wrote a new range of their own: the manager\'s is the base, the old record is ignored and dropped',
    [rangesOn($later($allAt10, $byHand('15:00')), DAY_HANDOVER), isset($later($allAt10, $byHand('15:00'))['arrivalFloors'])], [null, false]);


$nineBooked = function (array $manual): array {
    $booked = array_merge(handoverStays(LEAVING_1615), array_map(
        fn (int $p): array => ['pitch' => $p, 'arrival' => '2026-10-31 17:00:00', 'departure' => '2026-11-02 07:30:00'], [1, 2, 3, 14]));
    return fromStays($booked, DAY_FULL, RECEPTION_END, 5, false, RECEPTION_START, $manual);
};
$rule = fn (string $len, array $extra = []): array => ['startDate' => '31/10/2026', 'endDate' => '31/10/2026', 'length' => $len] + $extra;
check('control: all 9 m pitches booked, the engine blocks 7.6 7.8 8.0 on 31/10',
    [wholeDayBlocked($nineBooked([]), '7.6', DAY_HANDOVER), wholeDayBlocked($nineBooked([]), '8.0', DAY_HANDOVER)], [true, true]);
$handRules = ['lengthRestrictions' => [$rule('7.6'), $rule('7.8'), $rule('8.0')]];
$onThe31 = fn (array $result): array => array_map(fn (string $l): bool => wholeDayBlocked($result, $l, DAY_HANDOVER), ['7.6', '7.8', '8.0']);
check('the manager blocked 7.6 7.8 8.0 for 31/10 personally: the engine adds no entry covering 31/10 for them (01/11 is not the manager\'s: still written)',
    [$onThe31($nineBooked($handRules)), wholeDayBlocked($nineBooked($handRules), '7.6', '01/11/2026')], [[false, false, false], true]);
check('the manager blocked only 7.6: the engine still writes all three lengths of the bucket for 31/10',
    $onThe31($nineBooked(['lengthRestrictions' => [$rule('7.6')]])), [true, true, true]);
check('a TIMED length rule of the manager\'s is not a whole-day block: the engine still writes',
    wholeDayBlocked($nineBooked(['lengthRestrictions' => [$rule('7.6', ['startTime' => '10:00', 'endTime' => '12:00']), $rule('7.8', ['startTime' => '10:00', 'endTime' => '12:00']), $rule('8.0', ['startTime' => '10:00', 'endTime' => '12:00'])]]), '7.6', DAY_HANDOVER), true);
check('the manager\'s lengths are not copied into the arrival hours either (no change to them)', $handRules, ['lengthRestrictions' => [$rule('7.6'), $rule('7.8'), $rule('8.0')]]);

// ── What the manager deleted (autoDismissed) ──
$gone = fn (array $dismissed): array => ['autoDismissed' => $dismissed + ['dates' => [], 'hours' => [], 'lengths' => []]];
check('deleted "30/10 full": the engine does not write it again', $withManual(LEAVING_1615, $gone(['dates' => ['30/10/2026']]))['arrivalDisabledDates'], []);
check('...and nothing per length for that night either', $withManual(LEAVING_1615, $gone(['dates' => ['30/10/2026']]))['lengthRestrictions'], []);
check('deleted "31/10 arrivals from 16:15": no range for 31/10', rangesOn($withManual(LEAVING_1615, $gone(['hours' => ['31/10/2026']])), DAY_HANDOVER), null);
check('a deletion for another date changes nothing', opensOn($withManual(LEAVING_1615, $gone(['hours' => ['01/11/2026']])), DAY_HANDOVER), '16:15');
check('deleted the 31/10 block of 7.6 7.8 8.0: the engine drops it for 31/10 (01/11 was not deleted)',
    [$onThe31($nineBooked($gone(['lengths' => [$rule('7.6'), $rule('7.8'), $rule('8.0')]]))), wholeDayBlocked($nineBooked($gone(['lengths' => [$rule('7.6'), $rule('7.8'), $rule('8.0')]])), '7.6', '01/11/2026')], [[false, false, false], true]);
check('...but not when only one of the three lengths was deleted',
    $onThe31($nineBooked($gone(['lengths' => [$rule('7.6')]]))), [true, true, true]);
$cover = availabilityManualCover($gone(['lengths' => [$rule('7.6'), $rule('7.8'), $rule('8.0')]]), ['2026-10-30', '2026-10-31']);
check('availabilityManualCover: bucket 6 (7.6-8.0 m) dismissed on 31/10 only', [$cover['dismissedBuckets']['2026-10-30'], $cover['dismissedBuckets']['2026-10-31']], [[], [6]]);

// ── Per-length arrival hours: the manager's case ──
// All eleven 9 m pitches are taken today (01/11) and leave tomorrow (02/11) at 11:30. Reception 08:30-19:15. The manager's wish:
// 7.6-8.0 m blocked today all day, and tomorrow from 08:30 until 11:30; every other length untouched.
$managerStays = [];
foreach (NINE_M as $pitch) {
    $managerStays[] = ['pitch' => $pitch, 'arrival' => '2026-10-30 14:00:00', 'departure' => '2026-11-02 11:30:00'];
}
$managerCase = fromStays($managerStays, '2026-11-01', '19:15', 3, false, '08:30', [], []);
check('today: 7.6 7.8 8.0 blocked for the whole day (no times)',
    array_values(array_filter($managerCase['lengthRestrictions'], fn (array $e): bool => $e['startDate'] === '01/11/2026' && !isset($e['startTime']))),
    [['startDate' => '01/11/2026', 'endDate' => '01/11/2026', 'length' => '7.6'],
     ['startDate' => '01/11/2026', 'endDate' => '01/11/2026', 'length' => '7.8'],
     ['startDate' => '01/11/2026', 'endDate' => '01/11/2026', 'length' => '8.0']]);
check('tomorrow: the same lengths blocked from 08:30 until 11:30',
    array_values(array_filter($managerCase['lengthRestrictions'], fn (array $e): bool => $e['startDate'] === '02/11/2026')),
    [['startDate' => '02/11/2026', 'endDate' => '02/11/2026', 'length' => '7.6', 'startTime' => '08:30', 'endTime' => '11:30'],
     ['startDate' => '02/11/2026', 'endDate' => '02/11/2026', 'length' => '7.8', 'startTime' => '08:30', 'endTime' => '11:30'],
     ['startDate' => '02/11/2026', 'endDate' => '02/11/2026', 'length' => '8.0', 'startTime' => '08:30', 'endTime' => '11:30']]);
check('no date-wide arrival range: a 5.4 m vehicle is not held back tomorrow morning', isset($managerCase['arrivalTimeRestrictions']), false);

// What the public form does with those rules (port of formRuleBlocks() in dev/add_reservations.php): a stay is refused when,
// on a day of the rule, it is on site at some moment inside the window.
$formBlocks = function (array $result, string $length, string $arrival, string $departure): bool {
    $iso = fn (string $d): string => substr($d, 6) . '-' . substr($d, 3, 2) . '-' . substr($d, 0, 2);
    foreach ($result['lengthRestrictions'] as $r) {
        if ($r['length'] !== $length || substr($arrival, 0, 10) > $iso($r['endDate']) || substr($departure, 0, 10) < $iso($r['startDate'])) {
            continue;
        }
        if (!isset($r['startTime'])) {
            return true;
        }
        for ($d = max($iso($r['startDate']), substr($arrival, 0, 10)); $d <= min($iso($r['endDate']), substr($departure, 0, 10)); $d = date('Y-m-d', strtotime("$d +1 day"))) {
            $from  = $d === substr($arrival, 0, 10) ? substr($arrival, 11, 5) : '00:00';
            $until = $d === substr($departure, 0, 10) ? substr($departure, 11, 5) : '23:59';
            if ($from < $r['endTime'] && $until > $r['startTime']) {
                return true;
            }
        }
    }

    return false;
};
check('form: 7.8 m arriving today 10:00, leaving 03/11, is refused', $formBlocks($managerCase, '7.8', '2026-11-01 10:00', '2026-11-03 10:00'), true);
check('form: 7.8 m arriving tomorrow 10:00 is refused (inside 08:30-11:30)', $formBlocks($managerCase, '7.8', '2026-11-02 10:00', '2026-11-03 10:00'), true);
check('form: 7.8 m arriving tomorrow 11:29 is refused', $formBlocks($managerCase, '7.8', '2026-11-02 11:29', '2026-11-03 11:29'), true);
check('form: 7.8 m arriving tomorrow 11:30 is accepted', $formBlocks($managerCase, '7.8', '2026-11-02 11:30', '2026-11-03 11:30'), false);
check('form: 5.4 m arriving tomorrow 09:00 is accepted (other lengths are not touched)', $formBlocks($managerCase, '5.4', '2026-11-02 09:00', '2026-11-03 09:00'), false);
check('form: 7.4 m arriving today 10:00 is accepted (its own 7.5 m pitches are free)', $formBlocks($managerCase, '7.4', '2026-11-01 10:00', '2026-11-03 10:00'), false);

// A timed rule covers ONE date: consecutive dates with the same window are separate rules (hours make sense for a single day).
$timed = availabilityTimedRules(['2026-11-02' => [6 => '11:30'], '2026-11-03' => [6 => '11:30'], '2026-11-05' => [6 => '11:30']], availabilityBuckets(OWN_PITCHES), '08:30');
check('02, 03 and 05 Nov: three rules per length, each with startDate = endDate',
    array_values(array_map(fn (array $r): string => "{$r['startDate']}-{$r['endDate']}", array_filter($timed, fn (array $r): bool => $r['length'] === '7.6'))),
    ['02/11/2026-02/11/2026', '03/11/2026-03/11/2026', '05/11/2026-05/11/2026']);

// Deleting a timed automatic rule (autoDismissed.lengths WITH times): not written again for that length and dates, any hours.
$dismissTimed = fn (array $lengths): array => ['autoDismissed' => ['dates' => [], 'hours' => [], 'lengths' => $lengths]];
$deleted = fromStays($managerStays, '2026-11-01', '19:15', 3, false, '08:30', $dismissTimed([
    ['startDate' => '02/11/2026', 'endDate' => '02/11/2026', 'length' => '7.6', 'startTime' => '08:30', 'endTime' => '11:30'],
]), []);
check('deleted the timed 7.6 rule of 02/11: 7.8 and 8.0 keep theirs, 7.6 loses it (whole-day block of 01/11 is untouched)',
    [array_column(array_filter($deleted['lengthRestrictions'], fn (array $e): bool => $e['startDate'] === '02/11/2026'), 'length'),
     wholeDayBlocked($deleted, '7.6', '01/11/2026')], [['7.8', '8.0'], true]);
$wholeDayDeleted = fromStays($managerStays, '2026-11-01', '19:15', 3, false, '08:30', $dismissTimed([
    ['startDate' => '02/11/2026', 'endDate' => '02/11/2026', 'length' => '7.6'],
]), []);
check('a whole-day deletion for 02/11 does not remove the timed rules (they are different lines)',
    array_column(array_filter($wholeDayDeleted['lengthRestrictions'], fn (array $e): bool => $e['startDate'] === '02/11/2026'), 'length'), ['7.6', '7.8', '8.0']);
check('the timed rules pass the store\'s own validation', configValidateAuto(['updatedAt' => '2026-11-01 09:00:00'] + $managerCase), null);

// ── The store's cap on automatic length rules is never exceeded (a refused save would stop all blocking) ──
// Every 9 m pitch: two nights on site, one free night, repeated for 400 days, leaving each time at a different quarter hour.
// That is a timed 7.6/7.8/8.0 rule on every third day plus a whole-day block on the other two: well over the cap if all were written.
$busySeason = [];
foreach (NINE_M as $pitch) {
    for ($d = 0; $d < 400; $d += 3) {
        $arrival   = date('Y-m-d', strtotime("2026-11-01 +{$d} days")) . ' 14:00:00';
        $departure = date('Y-m-d', strtotime("2026-11-01 +" . ($d + 2) . " days")) . sprintf(' %02d:%02d:00', 10 + intdiv($d, 3) % 4, (intdiv($d, 3) % 8) * 7 % 60);
        $busySeason[] = ['pitch' => $pitch, 'arrival' => $arrival, 'departure' => $departure];
    }
}
$season = fromStays($busySeason, '2026-11-01', '19:15', AVAILABILITY_HORIZON_NIGHTS, false, '08:30', [], []);
$timedCount = count(array_filter($season['lengthRestrictions'], fn (array $e): bool => isset($e['startTime'])));
check('a season of daily windows: the section stays within the store\'s cap and passes its validation',
    [count($season['lengthRestrictions']) <= CONFIG_MAX_AUTO_RULES, $timedCount > 0, configValidateAuto(['updatedAt' => '2026-11-01 09:00:00'] + $season)], [true, true, null]);


// ============================================================
//  Free pitches per pool (auto.lengthPools): what the form uses to place a whole booking
// ============================================================
echo PHP_EOL . '── Pools of pitches ──' . PHP_EOL;

// availabilityLeft() is availabilityBucketBlocked() counted: zero exactly when blocked, for every combination.
$mismatch = [];
foreach (range(0, 4) as $freeOwn) {
    foreach (range(0, 5) as $freeOverflow) {
        $left = availabilityLeft($freeOwn, $freeOverflow, AVAILABILITY_RESERVE);
        if (($left === 0) !== availabilityBucketBlocked($freeOwn, $freeOverflow, AVAILABILITY_RESERVE)) {
            $mismatch[] = [$freeOwn, $freeOverflow];
        }
    }
}
check('left is 0 exactly when the bucket is blocked (own 0-4, overflow 0-5)', $mismatch, []);
check('no own pitch, one overflow pitch: nothing left (the last overflow pitch is kept back)', availabilityLeft(0, 1, 1), 0);
check('no own pitch, three overflow pitches: two vehicles (the last one stays free)', availabilityLeft(0, 3, 1), 2);
check('two own pitches, five overflow pitches: 2 + 4', availabilityLeft(2, 5, 1), 6);

// The pools: disjoint, every usable pitch in exactly one, and the 7.5 m pitches seen from both sides.
$layout = availabilityPools(OWN_PITCHES);
$allPitches = array_merge(...$layout['pools']);
check('pools: no pitch is in two pools', count($allPitches), count(array_unique($allPitches)));
check('pools: 45-49 (closed for good) are in none', array_intersect($allPitches, OWN_PITCHES), []);
$usedByABucket = [];
foreach (availabilityBuckets(OWN_PITCHES) as $b) {
    $usedByABucket = array_merge($usedByABucket, $b['own'], $b['overflow']);
}
check('pools: exactly the pitches some bucket can use (pitch 44, a protected 7.5 m one, is in none)', [count($allPitches), array_values(array_diff(array_unique($usedByABucket), $allPitches))], [count(array_unique($usedByABucket)), []]);
$poolOf = function (int $pitch) use ($layout): int {
    foreach ($layout['pools'] as $i => $pitches) {
        if (in_array($pitch, $pitches, true)) {
            return $i;
        }
    }
    return -1;
};
$bucketOfLength = function (string $length) use ($layout): array {
    foreach ($layout['buckets'] as $b) {
        if (in_array($length, $b['lengths'], true)) {
            return $b;
        }
    }
    return [];
};
$pool75 = $poolOf(5);
check('the 7.5 m pitches are ONE pool', array_unique(array_map($poolOf, [5, 9, 12, 19, 25, 31, 38, 40, 41, 43])), [$pool75]);
check('...own for 7.2-7.4 m', $bucketOfLength('7.4')['own'], [$pool75]);
check('...overflow for 7.0 m, whose own pools are the 7 m pitches', [$bucketOfLength('7.0')['overflow'], $bucketOfLength('7.0')['own'] === [$poolOf(10), $poolOf(13)]], [[$pool75], true]);
check('7.6-8.0 m: the 9 m pool, nothing above', [$bucketOfLength('7.8')['own'], $bucketOfLength('7.8')['overflow']], [[$poolOf(1)], []]);

/** The "lengthPools" nights for a campsite where $taken pitches are busy on the night of 10/07/2030 (nights $first to $last). */
$poolsFor = function (array $taken, string $first = '2030-07-10', string $last = '2030-07-11'): ?array {
    return fromStays(stays($taken, $first, $last), TODAY, '19:30')['lengthPools'] ?? null;
};
$free = fn (array $section, int $night = 0): array => $section['nights'][$night]['free'];

// The manager's example for a group: all 7 m pitches busy, two 7.5 m pitches free, no 9 m pitch free.
$sevenOwn = [10, 13, 23, 26, 35, 36, 39];
$s75      = [5, 9, 12, 19, 25, 31, 38, 40, 41, 43];
$nineM    = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];
$scenario = $poolsFor(array_merge($sevenOwn, array_slice($s75, 0, 8), $nineM));
check('scenario: written, one entry for the night of 10/07', [$scenario['nights'][0]['startDate'], $scenario['nights'][0]['endDate'], count($scenario['nights'])], ['10/07/2030', '10/07/2030', 1]);
check('scenario: free pitches per pool: 7 m pools 0, 7.5 m pool 2, 9 m pool 0',
    [$free($scenario)[$poolOf(10)], $free($scenario)[$poolOf(13)], $free($scenario)[$pool75], $free($scenario)[$poolOf(1)]], [0, 0, 2, 0]);
check('scenario: pools not involved stay full (the 5.5 m pool has 6 free)', $free($scenario)[$poolOf(7)], 6);
check('scenario: reserve and buckets travel with the data', [$scenario['reserve'], count($scenario['buckets'])], [1, count($layout['buckets'])]);
check('an empty campsite writes no lengthPools at all', array_key_exists('lengthPools', fromStays([], TODAY, '19:30')), false);
check('two 5.5 m pitches busy, everything else free: plenty for any group, so not written',
    $poolsFor([7, 11]), null);
check('six 7 m pitches busy: written, because 6.6-6.8 m (whose overflow is the 7 m pool) could take only 2',
    $poolsFor([10, 13, 23, 26, 35, 36]) !== null, true);
check('a two-night stay with the same counts is ONE entry', count($poolsFor(array_merge($sevenOwn, array_slice($s75, 0, 8)), '2030-07-10', '2030-07-12')['nights']), 1);
check('...and it spans both nights', $poolsFor(array_merge($sevenOwn, array_slice($s75, 0, 8)), '2030-07-10', '2030-07-12')['nights'][0]['endDate'], '11/07/2030');
$twoStays = array_merge(
    stays(array_merge($sevenOwn, array_slice($s75, 0, 8)), '2030-07-10', '2030-07-12'),
    stays([2], '2030-07-11', '2030-07-12'));      // one more pitch (a 9 m one) busy on the second night only
$twoNights = fromStays($twoStays, TODAY, '19:30')['lengthPools'];
check('different counts on the second night: two entries', [count($twoNights['nights']), $twoNights['nights'][1]['startDate']], [2, '11/07/2030']);

// The manager deleted an automatic block for a night: the form must not refuse there.
$busy = stays(array_merge($sevenOwn, array_slice($s75, 0, 8), $nineM), '2030-07-10', '2030-07-11');
$dismissAll = fromStays($busy, TODAY, '19:30', AVAILABILITY_HORIZON_NIGHTS, false, null, ['autoDismissed' => ['dates' => ['10/07/2030'], 'hours' => [], 'lengths' => []]], []);
check('a night whose "date full" entry the manager deleted is not written', array_key_exists('lengthPools', $dismissAll), false);

// The store accepts what the engine writes, even for a full season, and stays within its cap.
check('the pools section passes the store\'s own validation', configValidateAuto(['updatedAt' => '2030-07-01 09:00:00', 'lengthPools' => $scenario]), null);
check('a season of daily windows: lengthPools stays within the store\'s cap and validates',
    [count($season['lengthPools']['nights'] ?? []) <= CONFIG_MAX_POOL_RUNS, configValidateAuto(['updatedAt' => 'x'] + $season)], [true, null]);

// ── The file the form receives stays valid ──
require_once dirname(__DIR__) . '/app/includes/config_store.php';
check('the engine\'s section with arrival hours passes the store\'s own validation', configValidateAuto(['updatedAt' => '2026-10-30 09:00:00'] + $example), null);

// ── Departure limits: until what time may a stay LEAVE? (auto.departureLimits) ──
// Scenario (the manager's, with the rules of 29/11/2026): every 7.5 m and 9 m pitch is taken from the 3rd to the 8th, except the ones named in
// each case. A pitch free on the night of the 5th may get its next guest on the 6th at a given time: a 7.2/7.4 m stay that sleeps there on
// the 5th must leave the 6th ONE HOUR before that time (AVAILABILITY_DEPARTURE_MARGIN_MINUTES, room for a late guest). ONE pitch free on the
// night is already blocked (the last own pitch is kept back, nothing above it free), so every case starts from at least two.
$own75 = [5, 9, 12, 19, 25, 31, 38, 40, 41, 43];
$nineM = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30];
$stay  = fn (array $pitches, string $from, string $to): array => array_map(fn (int $p): array => ['pitch' => $p, 'arrival' => $from, 'departure' => $to], $pitches);
/**
 * $free5: pitch => next arrival on the 6th ('HH:MM:SS', null = nobody comes): free on the night of the 5th.
 * $leave6: pitches whose guest leaves on the 6th at 16:00: free on the night of the 6th, empty from 16:00.
 * Everything else of the 7.5 m and 9 m pitches is taken from the 3rd to the 8th.
 */
$scene = function (array $free5, array $leave6 = []) use ($own75, $nineM, $stay): array {
    $busy = array_diff(array_merge($own75, $nineM), array_keys($free5), $leave6);
    $out  = array_merge($stay($busy, '2030-07-03 14:00:00', '2030-07-08 10:00:00'), $stay($leave6, '2030-07-03 14:00:00', '2030-07-06 16:00:00'));
    foreach ($free5 as $pitch => $next) {
        if ($next !== null) {
            $out = array_merge($out, $stay([$pitch], "2030-07-06 {$next}", '2030-07-08 10:00:00'));
        }
    }

    return $out;
};
// $nightOnly null = the engine's default (night-only). The two modes are stated explicitly where the difference is the point.
$limitsOf = fn (array $stays, ?bool $nightOnly = null, array $manual = [], string $start = '08:30'): array =>
    availabilityFromStays($stays, '2030-07-05', '19:15', 5, $nightOnly ?? AVAILABILITY_NIGHT_ONLY, $start, $manual, [], OWN_PITCHES);
$only74 = fn (array $auto): array => array_values(array_filter($auto['departureLimits'] ?? [], fn (array $l): bool => $l['length'] === '7.4'));
$blocks74 = fn (array $auto, string $date): bool => count(array_filter($auto['lengthRestrictions'], fn (array $r): bool => $r['length'] === '7.4' && $r['startDate'] <= $date && $r['endDate'] >= $date)) > 0;

// ONE pitch free on the night: blocked outright (so there is nothing to limit).
$one = $limitsOf($scene([25 => '15:30:00'], [38, 40]));
check('one pitch free on the 5th, nothing above: 7.4 m is blocked on the 5th (the last own pitch is kept back), no limit needed',
    [$blocks74($one, '05/07/2030'), array_key_exists('departureLimits', $one)], [true, false]);

// A. Two pitches free on the 5th (#25 comes on the 6th at 15:30, #31 at 17:45), nobody leaves on the 6th: the night of the 6th is full.
// Whole-day mode: the whole 6th is blocked and nobody may leave then anyway. Night-only mode (the default): a guest may leave on the 6th, so the limit protects the pitch.
$fullSixth = $scene([25 => '15:30:00', 31 => '17:45:00']);
$a = $limitsOf($fullSixth, false);
check('whole-day mode, night 6 full: the whole-day block on the 6th already refuses the departure, no limit written',
    [wholeDayBlocked($a, '7.4', '06/07/2030'), array_key_exists('departureLimits', $a)], [true, false]);
$an = $limitsOf($fullSixth);
check('night-only mode (the default): the 6th is not blocked for a guest who only leaves', wholeDayBlocked($an, '7.4', '06/07/2030'), false);
check('...7.4 m must leave on the 6th by 14:30, an hour before the 15:30 arrival (after that only one pitch would serve the stay: the last, kept back)',
    $only74($an), [['date' => '06/07/2030', 'length' => '7.4', 'latest' => '14:30']]);
check('...7.2 m gets the same limit (same bucket)', in_array(['date' => '06/07/2030', 'length' => '7.2', 'latest' => '14:30'], $an['departureLimits'] ?? [], true), true);
check('...no other length is limited', array_values(array_unique(array_column($an['departureLimits'] ?? [], 'length'))), ['7.2', '7.4']);
check('...and the sleeping is refused by the night window (19:16-23:59) on the 6th and 7th',
    array_values(array_map(fn (array $r): string => $r['startDate'] . '-' . $r['endDate'] . ' ' . $r['startTime'] . '-' . $r['endTime'], array_filter($an['lengthRestrictions'], fn (array $r): bool => $r['length'] === '7.4' && isset($r['startTime']) && $r['startTime'] === '19:16'))),
    ['06/07/2030-07/07/2030 19:16-23:59']);

// B. Two guests leave on the 6th at 16:00: the night of the 6th is open (two own pitches), arrivals from 16:00. Either mode: the limit stops a late departure.
$b = $limitsOf($scene([25 => '15:30:00', 31 => '17:45:00'], [38, 40]));
check('night 6 open through #38 and #40: 7.4 m must leave on the 6th by 14:30', $only74($b), [['date' => '06/07/2030', 'length' => '7.4', 'latest' => '14:30']]);
check('the limit sits beside the arrival hours of the same day (7.4 m: no arrivals until 16:00)',
    array_values(array_map(fn (array $r): string => $r['startDate'] . ' ' . $r['startTime'] . '-' . $r['endTime'], array_filter($b['lengthRestrictions'], fn (array $r): bool => $r['length'] === '7.4' && isset($r['startTime']) && $r['startTime'] === '08:30'))),
    ['06/07/2030 08:30-16:00']);
check('the store accepts the departure limits the engine writes', configValidateAuto(['updatedAt' => 'x'] + $b), null);
check('whole-day mode gives the same limit when the night is open (the day is not blocked for length)', $only74($limitsOf($scene([25 => '15:30:00', 31 => '17:45:00'], [38, 40]), false)), $only74($b));

// The margin, the rounding and the latest moment.
check('the margin: the next guest at 15:30 -> leave by 14:30', $only74($b)[0]['latest'] ?? null, '14:30');
check('rounded DOWN to the step: the next guest at 15:37 -> 14:37 -> leave by 14:30 (never promise a pitch that is gone)',
    $only74($limitsOf($scene([25 => '15:37:40', 31 => '17:45:00'], [38, 40])))[0]['latest'] ?? null, '14:30');
check('three pitches free on the 5th, #25 at 15:30, #31 at 17:45, #38 all day: leave by 16:45 (two pitches are still there until then)',
    $only74($limitsOf($scene([25 => '15:30:00', 31 => '17:45:00', 38 => null], [40, 41])))[0]['latest'] ?? null, '16:45');
check('four pitches free, two of them all day: nobody is held back, no limit',
    array_key_exists('departureLimits', $limitsOf($scene([25 => '15:30:00', 31 => '17:45:00', 38 => null, 40 => null], [41, 43]))), false);
check('two pitches free, one of them all day: leaving after 14:30 would leave ONE pitch, the last: limit 14:30',
    $only74($limitsOf($scene([25 => '15:30:00', 31 => null], [38, 40])))[0]['latest'] ?? null, '14:30');
$margins = function (int $margin) use ($scene): array {
    $stays = $scene([25 => '15:30:00', 31 => '17:45:00'], [38, 40]);
    $out = availabilityDepartureLimits($stays, availabilityOccupancy($stays, '2030-07-05', 5), [], [], '08:30', '19:15', 15, null, OWN_PITCHES, $margin);

    return array_values(array_unique($out['limits']['2030-07-06'] ?? []));
};
check('margin 0 (a parameter): the limit is the arrival time itself, 15:30', $margins(0), ['15:30']);
check('margin 90: 14:00', $margins(90), ['14:00']);

// The margin is for GUESTS. A frozen window (the manager keeps pitches empty from a given time) starts exactly when it says.
$frozenAt = function (string $time) use ($scene, $limitsOf, $only74): ?string {
    $busy  = $scene([25 => null, 31 => null], [38, 40]);   // #25 and #31 free on the 5th, nobody comes
    $busy  = array_values(array_filter($busy, fn (array $s): bool => !in_array($s['pitch'], [25, 31], true)));
    foreach ([25, 31] as $p) {
        $busy[] = ['pitch' => $p, 'arrival' => "2030-07-06 {$time}:00", 'departure' => '2030-07-06 18:00:00', 'frozen' => true];
    }

    return $only74($limitsOf($busy))[0]['latest'] ?? null;
};
check('two pitches frozen on the 6th from 12:00: leave by 12:00 (no margin: the window starts exactly then)', $frozenAt('12:00'), '12:00');
check('the same two pitches with a GUEST arriving at 12:00: leave by 11:00 (the margin)',
    $only74($limitsOf($scene([25 => '12:00:00', 31 => '12:00:00'], [38, 40])))[0]['latest'] ?? null, '11:00');
check('availabilityWindowStays marks what it makes as frozen (so the margin can tell them from guests)',
    array_unique(array_column(availabilityWindowStays([['pitch' => 25, 'arrival' => '2030-07-06 12:00:00', 'departure' => '2030-07-06 16:00:00']], '08:30', '19:15'), 'frozen')), [true]);

// A next guest before reception opens or after it closes does not limit anybody (frozen windows start at 00:00 of the first busy night).
check('the next guests arrive after reception closes (20:00 and 21:00): no limit',
    array_key_exists('departureLimits', $limitsOf($scene([25 => '20:00:00', 31 => '21:00:00'], [38, 40]))), false);
check('an "arrival" at 00:00 (a frozen window) is ignored',
    array_key_exists('departureLimits', $limitsOf($scene([25 => '00:00:00', 31 => '00:00:00'], [38, 40]))), false);

// The margin can push the limit before reception opens: then no departure is possible and the night is full for the bucket.
$early = $limitsOf($scene([25 => '09:00:00', 31 => null], [38, 40]));
check('the next guest at 09:00, margin 1 h -> 08:00, before reception opens (08:30): no limit written, the night itself is blocked',
    [array_key_exists('departureLimits', $early), $blocks74($early, '05/07/2030')], [false, true]);
// Reception opens at 08:40 and the next guest comes at 09:40: 08:40 after the margin, a valid limit; at 09:30 it falls to 08:30 -> before opening -> blocked.
$tight = $limitsOf($scene([25 => '09:30:00', 31 => null], [38, 40]), null, [], '08:40');
check('reception opens at 08:40, the next guest at 09:30 -> 08:30 after the margin: before opening, the night is blocked',
    [array_key_exists('departureLimits', $tight), $blocks74($tight, '05/07/2030')], [false, true]);

// What the manager blocks by hand is left alone.
$hand = ['lengthRestrictions' => [['startDate' => '06/07/2030', 'endDate' => '06/07/2030', 'length' => '7.2'], ['startDate' => '06/07/2030', 'endDate' => '06/07/2030', 'length' => '7.4']]];
check('the manager blocked 7.2 and 7.4 m on the 6th (whole-day length rules of their own): they refuse the departure, no limit',
    array_key_exists('departureLimits', $limitsOf($scene([25 => '15:30:00', 31 => '17:45:00'], [38, 40]), null, $hand)), false);

// A date that is full for EVERY length is not a length rule: it goes to arrivalDisabledDates, and the form lets a guest LEAVE on such a date (it is
// not a night of the stay). The limit is what protects the pitches there. (The manager's example: everything booked from the 6th at 13:30.)
$everything = array_map(fn (int $p): array => ['pitch' => $p, 'arrival' => '2030-07-06 13:30:00', 'departure' => '2030-07-08 10:00:00'], range(1, 44));
$full = $limitsOf($everything);
check('everything booked from the 6th at 13:30: the 6th is a full DATE (arrivalDisabledDates), not a set of length rules',
    [in_array('06/07/2030', $full['arrivalDisabledDates'], true), $blocks74($full, '06/07/2030')], [true, false]);
check('...so a stay that sleeps on the 5th must leave on the 6th by 12:30 (7.4 m, an hour before the 13:30 arrivals)', $only74($full), [['date' => '06/07/2030', 'length' => '7.4', 'latest' => '12:30']]);
$limitedLengths = array_values(array_unique(array_column($full['departureLimits'] ?? [], 'length')));
sort($limitedLengths);
check('...and so does every other length of the form', $limitedLengths, array_values(array_unique(availabilityFormLengths())));
check('the store accepts them', configValidateAuto(['updatedAt' => 'x'] + $full), null);

// A date the MANAGER disabled by hand is the same: the manager's arrivalDisabledDates does not stop a departure, so the limit is still written there.
$handDate = ['arrivalDisabledDates' => ['06/07/2030']];
check('the manager disabled the 6th by hand (arrivalDisabledDates): a departure on it is allowed, so the limit is still written',
    $only74($limitsOf($scene([25 => '15:30:00', 31 => '17:45:00'], [38, 40]), null, $handDate)), [['date' => '06/07/2030', 'length' => '7.4', 'latest' => '14:30']]);

// ── Night entries and the manager's deletions (Blocco Date, the cross on an automatic line) ──
// In night-only mode (the default) an automatic block is a timed line (19:16-23:59), and bUI records the deletion of a timed line WITH its times.
// The engine must read that as "the night block is deleted", or it would write the line again at its next run.
$nineBooked = array_map(fn (int $p): array => ['pitch' => $p, 'arrival' => '2030-07-06 15:30:00', 'departure' => '2030-07-08 10:00:00'], $nineM);   // the 9 m pitches: taken from the 6th (the night of the 6th)
$nightLines = fn (array $auto): array => array_values(array_map(fn (array $r): string => $r['startDate'] . '-' . $r['endDate'], array_filter($auto['lengthRestrictions'],
    fn (array $r): bool => $r['length'] === '7.8' && ($r['startTime'] ?? '') === '19:16')));
$gone = fn (array $rows): array => ['autoDismissed' => ['dates' => [], 'hours' => [], 'lengths' => $rows]];
$row  = fn (string $length, array $times = []): array => ['startDate' => '06/07/2030', 'endDate' => '07/07/2030', 'length' => $length] + $times;
check('night-only: the 9 m class gets a night line for the nights of the 6th and 7th', $nightLines($limitsOf($nineBooked)), ['06/07/2030-07/07/2030']);
$deleted = $limitsOf($nineBooked, null, $gone(array_map(fn (string $l): array => $row($l, ['startTime' => '19:16', 'endTime' => '23:59']), ['7.6', '7.8', '8.0'])));
check('the manager deleted that line (recorded with its times): the engine does not write it again', $nightLines($deleted), []);
check('...the departure limit on the 6th protects the stays of the night of the 5th, which the manager did not touch: it is still written',
    array_values(array_filter($deleted['departureLimits'] ?? [], fn (array $l): bool => $l['length'] === '7.8' && $l['date'] === '06/07/2030')), [['date' => '06/07/2030', 'length' => '7.8', 'latest' => '14:30']]);
check('deleting only 7.6 and 7.8 m leaves 8.0 m: the bucket is not "all deleted", the line stays',
    $nightLines($limitsOf($nineBooked, null, $gone(array_map(fn (string $l): array => $row($l, ['startTime' => '19:16', 'endTime' => '23:59']), ['7.6', '7.8'])))), ['06/07/2030-07/07/2030']);
check('a deleted whole-day line (recorded without times, e.g. from the whole-day mode) deletes the night line too',
    $nightLines($limitsOf($nineBooked, null, $gone(array_map(fn (string $l): array => $row($l), ['7.6', '7.8', '8.0'])))), []);
check('a deleted ARRIVAL-HOURS line (it ends at a length\'s opening time, not at 23:59) does not delete the night block',
    $nightLines($limitsOf($nineBooked, null, $gone(array_map(fn (string $l): array => $row($l, ['startTime' => '08:30', 'endTime' => '13:00']), ['7.6', '7.8', '8.0'])))), ['06/07/2030-07/07/2030']);
check('a line deleted for other dates does not touch these nights',
    $nightLines($limitsOf($nineBooked, null, $gone(array_map(fn (string $l): array => ['startDate' => '20/07/2030', 'endDate' => '21/07/2030', 'length' => $l, 'startTime' => '19:16', 'endTime' => '23:59'], ['7.6', '7.8', '8.0'])))), ['06/07/2030-07/07/2030']);

// Without reception hours there is nothing to compare with: like the arrival hours, the step is off.
check('no reception hours: no departure limits',
    array_key_exists('departureLimits', availabilityFromStays($scene([25 => '15:30:00', 31 => '17:45:00'], [38, 40]), '2030-07-05', null, 5, AVAILABILITY_NIGHT_ONLY, null, [], [], OWN_PITCHES)), false);

// The pure pieces.
check('availabilityArrivals: the earliest arrival of the day per pitch, seconds cut off',
    availabilityArrivals([['pitch' => 25, 'arrival' => '2030-07-06 15:30:59'], ['pitch' => 25, 'arrival' => '2030-07-06 17:00:00'], ['pitch' => 9, 'arrival' => '2030-07-07 09:00:00']], ['2030-07-06']),
    ['2030-07-06' => [25 => 930]]);
check('availabilityDepartureRules: one entry per length option, sorted by date then length',
    availabilityDepartureRules(['2030-07-07' => [0 => '10:00'], '2030-07-06' => [array_key_last(availabilityBuckets(OWN_PITCHES)) => '15:30']], availabilityBuckets(OWN_PITCHES))[0]['date'], '06/07/2030');

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
