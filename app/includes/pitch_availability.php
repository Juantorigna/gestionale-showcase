<?php
declare(strict_types=1);

// ============================================================
//  pitch_availability.php — Which dates and lengths must the form stop offering?
//  Location : app/includes/pitch_availability.php
//
//  Stage 3-4 of the engine workflow (README): runs after the allocation and
//  turns "who sits where" into the "auto" section of config2.json.
//  Pure: values in, values out. No database, no file, no output. Tests:
//  tests/pitch_availability_test.php.
//
//  The rule, per NIGHT and per length bucket
//    The length the client declares is FINAL (R1): the engine adds nothing to it. A bucket is a group of form
//    lengths that fit exactly the same pitches, e.g. 5.0, 5.2, 5.4 m (all fit a 5.5 m pitch). For each bucket:
//      own pitches      = eligible pitches of the SMALLEST pitch size that is long enough for the length
//                         (6.5 m and 6.8 m pitches count as one size). 5.0 m -> the 5.5 m pitches; 7.0 m -> the 7 m
//                         pitches; 6.6 m -> only the 6.8 m pitches (the 6.5 m ones are too short).
//      overflow pitches = the other eligible pitches: the NEXT size up, plus the general pitches
//                         4, 13, 26, 39 wherever they fit (4 up to 6.5 m, 13/26/39 up to 7.0 m)
//    The bucket is BLOCKED for a night when (manager's rule of 29/11/2026, availabilityBucketBlocked()):
//      1. no own pitch is free   AND   at most AVAILABILITY_RESERVE (1) overflow pitch is free; or
//      2. no overflow pitch is free   AND   just ONE own pitch is left.
//    Meaning of 1: a 5.0 m vehicle may spill onto the 6 m pitches (and the general ones) only while more than one
//    remains; the last one is kept for the vehicles that need it. The same rule applies at every step of the
//    ladder (5.5 -> 6, 6 -> 6.5/6.8, 6.5/6.8 -> 7, 6.8 -> 7, 7 -> 7.5, 7.5 -> 9; 7.2-7.4 m keep TWO 9 m pitches back).
//    Meaning of 2: once the class above has nothing to give, the last own pitch is kept back too (the whole class is
//    "full" for the public). A bucket with no pitch above it (7.6-8.0 m: the 9 m class) has no pitch free above by
//    definition, so it is blocked when ONE 9 m pitch is left, and when none is.
//    Before 29/11/2026 there was only condition 1: the last own pitch could always be booked.
//    A frozen pitch counts as busy (the manager keeps 45-49 closed with permanent freezes); protected pitches
//    (7.5 m and above) count only for buckets that may use them; power flexibility is not counted.
//
//  Before 26/11/2026 the engine rounded every length up (7.0 m was counted as 7.5 m), kept the last TWO pitches
//  of the next size back and used one shared pool at the two ends of the ladder. All three are gone: see
//  docs/auto_piazzola_rules.md, R1 and R6.
//
//  What "night N" means
//    A stay occupies a pitch for night N when its arrival DATE is N or earlier and its
//    departure DATE is after N. A guest leaving on N therefore does not occupy night N.
//
//  What is written
//    • every bucket blocked on a night            -> the date goes to arrivalDisabledDates
//      (the form greys it out and says "fully booked");
//    • only some buckets blocked on a night       -> lengthRestrictions, one entry per
//      length option of each blocked bucket (the form matches `length` exactly), one entry
//      per run of consecutive blocked nights;
//    • by default (AVAILABILITY_NIGHT_ONLY = true, since 29/11/2026) an entry carries a time window starting one minute
//      after reception closes, so only stays that SLEEP the night are refused: a guest who only DEPARTS on the first blocked
//      date is accepted, and the departure limit (below) keeps him from leaving after the next guest arrives.
//      With AVAILABILITY_NIGHT_ONLY = false an entry blocks the WHOLE DAY: every vehicle of that length is refused for any stay
//      that touches the date, including a guest who only departs that day (the earlier choice: a full day is full).
//
//  The second rule: WHEN on a day may a length arrive? (arrival windows)
//    The first rule counts whole nights. It cannot see that on a day when guests leave, the
//    pitches are not empty at 09:15: each one becomes free only when its guest departs. Example:
//    on 30/10 every pitch is taken (the date is blocked), on 31/10 the night rule sees free
//    pitches (the guests leave that day), yet at 09:15 nobody has left. Accepting an arrival at
//    09:15 would promise a pitch that does not exist yet.
//    So, for every day D and every bucket that the night rule leaves open:
//      1. take the bucket's own and overflow pitches and keep the pitches that are not
//         occupied on night D (the same "free" the night rule uses);
//      2. a pitch is empty from the departure time of its last guest on D (from the start of the
//         day if nobody leaves on D);
//      3. at each moment of the day the bucket is judged by the NIGHT RULE's own test, on the pitches empty at
//         that moment (both conditions of availabilityBucketBlocked(), on the pitches empty then);
//      4. the bucket OPENS at the first moment it passes, rounded up to AVAILABILITY_ARRIVAL_STEP_MINUTES.
//         Before that time arrivals are refused. (Manager's decision of 26/11/2026: a length is not held back by a share
//         of its pool; before, the bucket waited until 30 % of its pool was empty. Since 29/11/2026 condition 2 of the
//         block holds a length back while only ONE own pitch is empty and nothing above it is.)
//    //    Opening before the reception starts = no restriction. If that never happens while the reception
//    is open (or the opening time falls after it closes) the bucket is blocked for the whole day
//    (an ordinary whole-day length entry, as the night rule writes).
//    The form's arrivalTimeRestrictions is per date, not per length, so the result is split (availabilitySplitWindows):
//      • what EVERY open bucket shares (the earliest opening, only when all buckets not blocked all day wait) is one
//        arrival range from that time until reception closes: arrivalTimeRestrictions["31/10/2026"] =
//        [{"start":"16:15","end":"19:15"}]. The form accepts an arrival on that date only inside the range and does not
//        touch stays that merely pass through or depart on it;
//      • a bucket that opens LATER gets timed length rules (availabilityTimedRules): one per length option, from reception
//        opening to its opening time, on that date. Example: all 9 m pitches taken today, free from 11:30 tomorrow ->
//        7.6, 7.8, 8.0 m blocked all day today (whole-day rules) and 08:30-11:30 tomorrow; other lengths untouched.
//        The form refuses a stay that is on site at any moment of such a window (a departure inside it too): README.
//    Re-run the engine after a guest announces another departure time and the ranges move with it.
//
//  The third output: the free pitches per POOL (auto.lengthPools), for group bookings
//    The two rules above only say "blocked / not blocked". A group needs more: with ONE 7 m pitch left, two 7 m
//    vehicles must be refused although one is fine, and, because buckets share pitches (the 7.5 m pitches are the
//    overflow of 7.0 m and the own pitches of 7.2-7.4 m), a group MIXING lengths (7.0 + 7.4 + 7.4 with two 7.5 m
//    pitches free) must be judged on the shared pitches, never bucket by bucket.
//    A POOL is a set of pitches that every bucket treats the same way (own / overflow / unusable). Pools never overlap,
//    so counting free pitches per pool counts each pitch once. The engine writes:
//      • once: the default reserve, and per bucket its lengths, its own pools, its overflow pools (indexes into the free list)
//        and its own reserve (1, except 2 for 7.2-7.4 m, whose overflow is the 9 m pitches: the manager's exception);
//      • per run of nights with identical counts: the free pitches of every pool.
//    The form then tries to place the vehicles of the booking on those pools (exact search, at most 4 vehicles).
//    The reserve is judged against the counts BEFORE the booking: a bucket's vehicles may overflow while
//    (free overflow pitches - reserve) lets them, whatever else the same booking takes. Physical room is counted
//    vehicle by vehicle. For one bucket this gives exactly the "left" of availabilityLeft().
//    Only scarce nights are written: those where some bucket could take fewer than AVAILABILITY_MAX_VEHICLES
//    vehicles. A night not listed has plenty for any booking (the form allows at most 4 vehicles).
//    Nights where the manager deleted an automatic block are not written (the manager's deletion stands).
//
//  The fourth output: until what time may a stay LEAVE? (auto.departureLimits)
//    The night rule counts pitches free on night N, and the arrival-hours rule looks at the guests who LEAVE on a day. Neither
//    looks at the guests who ARRIVE on the next day. A pitch free tonight may get its next guest tomorrow at 15:30: a stay
//    that sleeps tonight on it must be gone by 15:30, or two guests meet on one pitch (the allocator then has no pitch for one).
//    So, for every night N (D = the day after) and every bucket the night rule leaves open: each pitch of the bucket that is
//    free on N is usable until one hour (AVAILABILITY_DEPARTURE_MARGIN_MINUTES) before its next arrival on D (or all day); the
//    LATEST departure is the latest moment at which the night rule's own test still passes on the pitches usable until then.
//    Written as a list of {"date":"06/12/2026","length":"7.4","latest":"14:30"} (next guest at 15:30): a stay of that length
//    that LEAVES on that date after that time is refused.
//    Why a separate list and not a timed length rule (like the arrival hours): the form's timed rules refuse any stay on site in
//    the window, and a window from 15:30 to the end of the day would also refuse the guests who ARRIVE that afternoon on another
//    pitch. A departure limit looks at the departure alone. The public form's departure field is a DATE only (the server stores
//    midnight) and a stay is counted in 24-hour periods, so the guest leaves at the time of day he arrived: the form compares the
//    ARRIVAL's time of day with the limit on the departure date, and for the guest this reads "arrive earlier or leave another day".
//    Not written when the form already refuses the DEPARTURE on that day for the length: a whole-day length rule (the manager's, or the
//    engine's while AVAILABILITY_NIGHT_ONLY is false), nor when nobody arrives on the pitch free tonight. A date that is full for EVERY
//    length is different: it is an entry of arrivalDisabledDates, not a length rule, and the form lets a guest leave on it (it is not a
//    night of the stay), so the limit IS written there ("everything is booked from the 6th at 13:30": leave by 12:30).
//    Limits of the stays that spend SEVERAL nights are not judged: a pitch must then be free on all of them (README, "Not done").
//
//  Provides:
//    • availabilityBuckets()      — length buckets with their own/overflow pitches
//    • availabilityBlockedNights() — which buckets are blocked on which nights
//    • availabilityLeft()         — vehicles a bucket can still accept on one night (0 = blocked)
//    • availabilityPools()        — the disjoint pools of pitches and what each bucket may use
//    • availabilityPoolsSection() — free pitches per pool per night, compiled into "lengthPools"
//    • availabilityArrivalWindows() — from which time of day each open bucket accepts arrivals
//    • availabilityArrivals() / availabilityDepartureLimits() / availabilityDepartureRules() — until what time a stay may leave
//    • availabilityCompile()      — blocked nights + arrival windows -> the "auto" section
//                                   (lengthRestrictions, arrivalDisabledDates, arrivalTimeRestrictions)
//    • availabilityFromStays()    — the above in one call
// ============================================================

require_once __DIR__ . '/pitch_rules.php';
require_once __DIR__ . '/pitch_inventory.php';
require_once __DIR__ . '/pitch_eligibility.php';
require_once __DIR__ . '/config_store.php';   // configIso(), configIntersectRanges()

/** Overflow pitches that must stay free for the next level before a bucket may spill onto it (manager: block at "only one left"). */
const AVAILABILITY_RESERVE = 1;

/**
 * Overflow pitches kept back for the 7.2-7.4 m bucket, whose overflow is the 9 m pitches (manager's exception, rules R2e): they
 * are blocked when no 7.5 m pitch is free AND at most TWO 9 m pitches are free, so the last two stay for 7.6 m and above.
 * Every other bucket keeps AVAILABILITY_RESERVE.
 */
const AVAILABILITY_RESERVE_EXCEPTION = 2;

/** The reserve of the bucket whose first length is $effectiveTenths (tenths of a metre): see the two constants above. */
function availabilityReserveFor(int $effectiveTenths): int
{
    return in_array($effectiveTenths, OVERFLOW_EXCEPTION_LENGTHS, true) ? AVAILABILITY_RESERVE_EXCEPTION : AVAILABILITY_RESERVE;
}

/** Most vehicles one booking can hold: the form's "Number of Vehicles" offers 1 to 4. A bucket with this many pitches left or more never refuses a booking. */
const AVAILABILITY_MAX_VEHICLES = 4;

/** How many nights ahead are evaluated, counting from the run date. */
const AVAILABILITY_HORIZON_NIGHTS = 400;

/**
 * true : only stays that sleep the night are refused (time window after reception closes); a guest who only LEAVES on a
 *        blocked day is accepted, as long as he leaves before the departure limit (see AVAILABILITY_DEPARTURE_MARGIN_MINUTES).
 *        Manager's decision of 29/11/2026.
 * false: a blocked day is blocked for every stay that touches it (the earlier choice: a full day is full).
 */
const AVAILABILITY_NIGHT_ONLY = true;

/**
 * Room kept before the next guest arrives (manager's decision of 29/11/2026): a pitch whose next guest comes at 15:30 is usable by a
 * stay that leaves by 14:30, so a late departure does not put two guests on one pitch. Applied to every next arrival.
 */
const AVAILABILITY_DEPARTURE_MARGIN_MINUTES = 60;

/** Do the general pitches (4, 13, 26, 39) count as overflow capacity? Rules R6: yes. */
const AVAILABILITY_COUNT_GENERAL = true;

/** Arrival windows open on a multiple of this many minutes: a departure at 16:07 opens at 16:15. */
const AVAILABILITY_ARRIVAL_STEP_MINUTES = 15;

/**
 * Reception hours used ONLY when config2.json has no globalAvailability start/end, by availabilityWindowStays().
 * They are the bounds of any real stay: nobody arrives after the end or leaves before the start. The normal source
 * is the manager's setting (Blocco Date); these are a fallback so that a closed window is never ignored.
 */
const AVAILABILITY_DEFAULT_RECEPTION_START = '08:30';
const AVAILABILITY_DEFAULT_RECEPTION_END   = '19:15';

/** The lengths of the public form, as strings: 5.0 to 8.0 m, step 0.2 (the form's own list). */
function availabilityFormLengths(): array
{
    $lengths = [];
    for ($tenths = 50; $tenths <= 80; $tenths += 2) {
        $lengths[] = sprintf('%.1f', $tenths / 10);
    }

    return $lengths;
}

/**
 * Group the form lengths by effective length and attach the pitches each group may use.
 *
 * @param int[] $closed Pitches closed for good by a permanent freeze (see availabilityClosedPitches). They are not
 *        capacity, so they are left out of every pool: counting them would change the "last pitch kept in reserve" rule.
 * @return array<int, array{effective: int, lengths: string[], own: int[], overflow: int[], reserve: int}>   reserve = overflow pitches kept back (availabilityReserveFor());  effective = the declared length of the first length of the bucket, in tenths
 *         Indexed 0.. from the shortest bucket to the longest.
 */
function availabilityBuckets(array $closed = []): array
{
    static $cache = [];   // one result per set of closed pitches: the data never changes during a request
    sort($closed);
    $key = implode(',', $closed);
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    // Step 1: group form lengths by their length in tenths of a metre (integers). The length is the declared one.
    $groups = [];
    foreach (availabilityFormLengths() as $length) {
        $effective = effectiveLengthTenths((float) $length);
        if ($effective !== null) {
            $groups[$effective][] = $length;
        }
    }
    ksort($groups);

    // Step 2: for each group, split the eligible pitches into own level and overflow.
    $inventory = pitchInventory();
    $buckets   = [];
    foreach ($groups as $effective => $lengths) {
        $ownLevel = vehicleLevel($effective);
        $own      = [];
        $overflow = [];
        foreach ($inventory as $number => $pitch) {
            // false = not a power vehicle: power flexibility is not counted (rules R6).
            if (in_array($number, $closed, true) || !pitchIsEligible($effective, false, $number, true)) {   // true: the 7.2/7.4 m exception counts (9 m pitches = overflow)
                continue;
            }
            if ($pitch['level'] === $ownLevel) {
                $own[] = $number;
            } elseif (!$pitch['general'] || AVAILABILITY_COUNT_GENERAL) {
                $overflow[] = $number;
            }
        }
        // Every form length is its own group (5.0, 5.2, 5.4, ...), but neighbouring lengths often fit exactly the
        // same pitches (5.0, 5.2 and 5.4 all fit the 5.5 m pitches). They are one bucket for blocking purposes:
        // merge a group into the previous one when both pitch lists are identical.
        $last = array_key_last($buckets);
        $reserve = availabilityReserveFor($effective);
        if ($last !== null && $buckets[$last]['own'] === $own && $buckets[$last]['overflow'] === $overflow && $buckets[$last]['reserve'] === $reserve) {
            $buckets[$last]['lengths'] = array_merge($buckets[$last]['lengths'], $lengths);
            continue;
        }
        $buckets[] = ['effective' => $effective, 'lengths' => $lengths, 'own' => $own, 'overflow' => $overflow, 'reserve' => $reserve];
    }

    return $cache[$key] = $buckets;
}

/**
 * Pitches closed for good: a permanent one-off freeze ("Fino a riattivazione", no weekly repeat) that is already
 * in force on $today. This is how the manager keeps pitches 45-49 out of the assignment: nothing in the code does.
 * Such a pitch is not capacity, so it must not count in the length pools (see availabilityBuckets).
 * A freeze that ends, starts later or repeats weekly is NOT closed for good: the pitch stays in the pool and
 * counts as busy while the freeze is in force.
 *
 * @param array[] $windows Frozen stays from pitchFreezeAsFixedStays(): pitch, arrival, departure, recurring.
 * @param string  $today   'YYYY-MM-DD'
 * @return int[] Sorted pitch numbers.
 */
function availabilityClosedPitches(array $windows, string $today): array
{
    $closed = [];
    foreach ($windows as $w) {
        if ($w['departure'] === null && empty($w['recurring']) && availabilityDay($w['arrival']) <= $today) {
            $closed[$w['pitch']] = true;
        }
    }
    $pitches = array_keys($closed);
    sort($pitches);

    return $pitches;
}

/**
 * Is a bucket blocked, given how many of its pitches are free?
 *
 * Manager's rule of 29/11/2026, two conditions (either one blocks):
 *   1. no own pitch free AND at most $reserve overflow pitches free (1 for every bucket, 2 for 7.2-7.4 m, whose overflow is the 9 m pitches);
 *   2. the pitches above are all taken (none free) AND just ONE own pitch is left: the last own pitch is kept back
 *      once the class above has nothing to give, because nobody could take its place.
 * A bucket without overflow (nothing above it: 7.6-8.0 m) has no pitch free above by definition, so condition 2 holds
 * for it too: it is blocked when ONE own pitch is left, and, by condition 1, when none is.
 * Before 29/11/2026 only condition 1 existed, and the last own pitch could always be booked.
 *
 *   freeOwn 0, freeOverflow <= reserve -> blocked      freeOwn 1, freeOverflow 0 -> blocked (new)
 *   freeOwn 1, freeOverflow 1          -> open         freeOwn 2, freeOverflow 0 -> open
 */
function availabilityBucketBlocked(int $freeOwn, int $freeOverflow, int $reserve): bool
{
    return ($freeOwn === 0 && $freeOverflow <= $reserve) || ($freeOverflow === 0 && $freeOwn === 1);
}

/** 'YYYY-MM-DD' of a 'YYYY-MM-DD HH:MM:SS' string. */
function availabilityDay(string $dateTime): string
{
    return substr($dateTime, 0, 10);
}

/**
 * Which pitches are occupied on which nights.
 *
 * @param array[] $stays Each: pitch (int), arrival, departure ('YYYY-MM-DD HH:MM:SS', departure null = never leaves).
 * @return array<string, array<int, true>> night 'YYYY-MM-DD' => [pitch => true]; every night of the horizon is a key.
 */
function availabilityOccupancy(array $stays, string $firstNight, int $nights): array
{
    $occupied = [];
    $nightList = [];
    $cursor = new DateTimeImmutable($firstNight);
    for ($i = 0; $i < $nights; $i++) {
        $key = $cursor->modify("+{$i} day")->format('Y-m-d');
        $nightList[] = $key;
        $occupied[$key] = [];
    }
    $last = $nightList[$nights - 1] ?? $firstNight;

    foreach ($stays as $stay) {
        $arrival   = availabilityDay($stay['arrival']);
        $departure = $stay['departure'] === null ? '9999-12-31' : availabilityDay($stay['departure']);
        // Nights N with arrival <= N < departure, clipped to the horizon.
        $from = max($arrival, $firstNight);
        $to   = min($departure, $last);   // departure day itself is not a night of this stay
        for ($day = new DateTimeImmutable($from); $day->format('Y-m-d') < $departure && $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
            $occupied[$day->format('Y-m-d')][$stay['pitch']] = true;
        }
    }

    return $occupied;
}

/**
 * For every night, the list of blocked bucket indexes (empty = nothing blocked).
 *
 * @param array<string, array<int, true>> $occupancy From availabilityOccupancy().
 * @return array<string, int[]> night => blocked bucket indexes
 */
function availabilityBlockedNights(array $occupancy, ?int $reserve = null, array $closed = []): array
{
    $buckets = availabilityBuckets($closed);
    $blocked = [];
    foreach ($occupancy as $night => $taken) {
        $blocked[$night] = [];
        foreach ($buckets as $index => $bucket) {
            $freeOwn      = count(array_filter($bucket['own'], fn (int $p): bool => !isset($taken[$p])));
            $freeOverflow = count(array_filter($bucket['overflow'], fn (int $p): bool => !isset($taken[$p])));
            if (availabilityBucketBlocked($freeOwn, $freeOverflow, $reserve ?? $bucket['reserve'])) {   // null: each bucket's own reserve
                $blocked[$night][] = $index;
            }
        }
    }

    return $blocked;
}

/**
 * How many vehicles of a bucket can still be accepted, given how many of its pitches are free.
 *
 * This is availabilityBucketBlocked() counted instead of answered. Take vehicles one at a time, each while the bucket is
 * not blocked: it takes an own pitch while one is free; when none is, it takes an overflow pitch, but only while MORE than
 * $reserve overflow pitches are free (the last $reserve are kept for the vehicles that need them).
 *   - something is free above: left = freeOwn + max(0, freeOverflow - $reserve);
 *   - nothing is free above:   left = max(0, freeOwn - 1), the last own pitch is kept back (condition 2 of the block).
 * Hence left === 0 exactly when the bucket is blocked.
 *   freeOwn 0, freeOverflow 1 -> 0 (blocked)        freeOwn 1, freeOverflow 0 -> 0 (blocked: the last own pitch is kept)
 *   freeOwn 0, freeOverflow 3 -> 2                  freeOwn 2, freeOverflow 0 -> 1
 *   freeOwn 1, freeOverflow 1 -> 1                  freeOwn 2, freeOverflow 5 -> 6
 */
function availabilityLeft(int $freeOwn, int $freeOverflow, int $reserve): int
{
    if ($freeOverflow === 0) {
        return max(0, $freeOwn - 1);
    }

    return $freeOwn + max(0, $freeOverflow - $reserve);
}

/**
 * The pools: disjoint sets of pitches, and for each bucket which pools it uses first (own) and which only as
 * overflow. Two pitches are in the same pool when every bucket treats them alike. Example: the 7.5 m pitches are
 * overflow for 7.0 m and own for 7.2-7.4 m, so they form one pool that is seen from both sides.
 *
 * @return array{pools: array<int, int[]>, buckets: array<int, array{lengths: string[], own: int[], overflow: int[], reserve: int}>}
 *         pools[i] = the pitch numbers of pool i (ordered by lowest pitch, so the indexes are stable between runs).
 */
function availabilityPools(array $closed = []): array
{
    $buckets = availabilityBuckets($closed);
    $bySignature = [];
    foreach (array_keys(pitchInventory()) as $number) {
        $signature = '';
        foreach ($buckets as $bucket) {
            $signature .= in_array($number, $bucket['own'], true) ? 'o' : (in_array($number, $bucket['overflow'], true) ? 'v' : '-');
        }
        if (trim($signature, '-') !== '') {   // a pitch no bucket can use (closed for good) is in no pool
            $bySignature[$signature][] = $number;
        }
    }
    uasort($bySignature, fn (array $a, array $b): int => $a[0] <=> $b[0]);

    $pools = [];
    $roles = [];   // pool index => signature
    foreach ($bySignature as $signature => $pitches) {
        $roles[count($pools)] = $signature;
        $pools[] = $pitches;
    }
    $out = [];
    foreach ($buckets as $index => $bucket) {
        $own = $overflow = [];
        foreach ($roles as $pool => $signature) {
            if ($signature[$index] === 'o') {
                $own[] = $pool;
            } elseif ($signature[$index] === 'v') {
                $overflow[] = $pool;
            }
        }
        $out[] = ['lengths' => $bucket['lengths'], 'own' => $own, 'overflow' => $overflow, 'reserve' => $bucket['reserve']];
    }

    return ['pools' => $pools, 'buckets' => $out];
}

/**
 * Compile the free pitches per pool into the "lengthPools" section (or null when no night is scarce).
 *
 * A night is written when some bucket could take fewer than $maxVehicles vehicles (availabilityLeft() on the pool counts,
 * the same number the blocks use, zero included: the form places the booking and a zero simply refuses it). Consecutive
 * nights with identical counts are one entry. Nights in $skipNights (the manager deleted an automatic block there) are
 * not written, so the manager's deletion is not overruled.
 *
 * @param array<string, array<int, true>> $occupancy From availabilityOccupancy(), nights in date order.
 * @param string[] $skipNights 'YYYY-MM-DD'
 * @return array{reserve: int, buckets: array[], nights: array<int, array{startDate: string, endDate: string, free: int[]}>}|null
 */
function availabilityPoolsSection(array $occupancy, array $closed = [], array $skipNights = [], int $reserve = AVAILABILITY_RESERVE, int $maxVehicles = AVAILABILITY_MAX_VEHICLES, int $maxRuns = CONFIG_MAX_POOL_RUNS): ?array
{
    $layout = availabilityPools($closed);
    $skip   = array_flip($skipNights);
    $runs   = [];
    $open   = null;   // [firstNight, lastNight, free[]]

    foreach ($occupancy as $night => $taken) {
        $free = [];
        foreach ($layout['pools'] as $pitches) {
            $free[] = count(array_filter($pitches, fn (int $p): bool => !isset($taken[$p])));
        }
        $scarce = false;
        foreach ($layout['buckets'] as $bucket) {
            $own      = array_sum(array_map(fn (int $i): int => $free[$i], $bucket['own']));
            $overflow = array_sum(array_map(fn (int $i): int => $free[$i], $bucket['overflow']));
            if (availabilityLeft($own, $overflow, $bucket['reserve']) < $maxVehicles) {
                $scarce = true;
                break;
            }
        }
        if ($scarce && !isset($skip[$night])) {
            if ($open !== null && $open[2] === $free) {
                $open[1] = $night;                 // same counts as the night before: extend the run
            } else {
                if ($open !== null) {
                    $runs[] = $open;
                }
                $open = [$night, $night, $free];   // different counts: a new run
            }
        } elseif ($open !== null) {
            $runs[] = $open;                       // plenty (or skipped): the run ends
            $open = null;
        }
    }
    if ($open !== null) {
        $runs[] = $open;
    }
    if ($runs === []) {
        return null;
    }

    // The store caps the entries (a refused save would stop ALL automatic blocking): keep the nearest dates.
    $nights = array_map(fn (array $r): array => ['startDate' => availabilityDmy($r[0]), 'endDate' => availabilityDmy($r[1]), 'free' => $r[2]], array_slice($runs, 0, $maxRuns));

    return ['reserve' => $reserve, 'buckets' => $layout['buckets'], 'nights' => $nights];   // 'reserve' = default; each bucket carries its own
}

/**
 * Minutes since midnight of a time of day. Accepts 'HH:MM', 'HH:MM:SS' or a full
 * 'YYYY-MM-DD HH:MM:SS'. Any seconds round UP to the next minute, so a pitch is never
 * counted as empty earlier than it is. Null when the text is not a time.
 */
function availabilityMinutes(string $text): ?int
{
    if (preg_match('/(?:^|\s)([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $text, $m) !== 1) {
        return null;
    }

    return (int) $m[1] * 60 + (int) $m[2] + (isset($m[3]) && (int) $m[3] > 0 ? 1 : 0);
}

/** Minutes since midnight -> 'HH:MM'. */
function availabilityHm(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

/**
 * When does each pitch stop being occupied by its last guest, on each day?
 *
 * Only the departure DAY matters: a pitch whose guest leaves on D at 16:15 is empty from 16:15 on D.
 * If two stays leave the same pitch on the same day, the later departure counts.
 *
 * @param array[] $stays Each: pitch, arrival, departure (departure null = never leaves: no entry).
 * @param string[] $days 'YYYY-MM-DD' days to collect (the horizon).
 * @return array<string, array<int, int>> day => [pitch => minutes since midnight of the last departure]
 */
function availabilityDepartures(array $stays, array $days): array
{
    $wanted = array_flip($days);
    $leaves = [];
    foreach ($stays as $stay) {
        if ($stay['departure'] === null) {
            continue;
        }
        $day = availabilityDay($stay['departure']);
        $time = availabilityMinutes($stay['departure']);
        if (!isset($wanted[$day]) || $time === null) {
            continue;
        }
        $leaves[$day][$stay['pitch']] = max($leaves[$day][$stay['pitch']] ?? 0, $time);
    }

    return $leaves;
}

/**
 * Closed windows (frozen pitches) as the stays the availability rules understand.
 *
 * A closed window [S, E) is busy even though no vehicle is on the pitch. Two things follow, and the plain
 * "arrival day <= night < departure day" count of availabilityOccupancy() gets the first one wrong for a window
 * that starts mid-week or ends before midnight, so it is decided here:
 *
 * 1. WHICH NIGHTS ARE BUSY. Night N means "sleeping from day N to day N+1". The most forgiving stay that sleeps
 *    night N arrives at reception closing on day N and leaves at reception opening on day N+1. It avoids the
 *    window only if
 *        it leaves STRICTLY before the window starts   (opening of day N+1 < S), or
 *        it arrives at or after the window ends        (closing of day N >= E).
 *    Strictly: a guest leaving exactly at opening does not free the pitch (the manager: nobody can leave before
 *    opening, so a pitch needed from opening must be empty the night before). If no stay can avoid the window
 *    the night is busy, and every length class counts the pitch as taken, whether or not a vehicle is there.
 *      Sunday 08:30-14:15, reception 08:30-19:15:  Saturday busy, Sunday free again.
 *      Whole Sunday (00:00 to Monday 00:00):        Saturday and Sunday busy.
 *      Wednesday 12:00-16:00:                       no night busy (a guest can leave at 08:30 and one can arrive at 19:15).
 *    This is also right for the plain freezes of before weekly repeats: a freeze starting on Sunday at 00:00 now
 *    makes Saturday night busy too, which is what the allocator already enforces (it refuses a stay that leaves
 *    on Sunday morning).
 *
 * 2. WHEN THE PITCH IS EMPTY AGAIN. The window's end is its "departure": the arrival-hours rule then opens
 *    the pitch to arrivals from that moment, like any guest leaving then (Sunday: from 14:15).
 *
 * @param array[] $windows Frozen stays: pitch, arrival (= window start), departure (= window end, null = never).
 * @param ?string $receptionStart globalAvailability.start 'HH:MM' (null: AVAILABILITY_DEFAULT_RECEPTION_START)
 * @param ?string $receptionEnd   globalAvailability.end   'HH:MM' (null: AVAILABILITY_DEFAULT_RECEPTION_END)
 * @return array[] Stays for availabilityFromStays(): pitch, arrival, departure, and frozen = true (not a guest: no margin before it).
 */
function availabilityWindowStays(array $windows, ?string $receptionStart, ?string $receptionEnd): array
{
    $open  = availabilityMinutes($receptionStart ?? AVAILABILITY_DEFAULT_RECEPTION_START) ?? availabilityMinutes(AVAILABILITY_DEFAULT_RECEPTION_START);
    $close = availabilityMinutes($receptionEnd ?? AVAILABILITY_DEFAULT_RECEPTION_END) ?? availabilityMinutes(AVAILABILITY_DEFAULT_RECEPTION_END);
    $at    = fn (DateTimeImmutable $day, int $minutes): string => $day->format('Y-m-d') . ' ' . availabilityHm($minutes) . ':00';

    $stays = [];
    foreach ($windows as $w) {
        $start = $w['arrival'];
        $end   = $w['departure'];
        $first = (new DateTimeImmutable(availabilityDay($start)))->modify('-1 day');
        $last  = $end === null ? $first->modify('+1 day') : new DateTimeImmutable(availabilityDay($end));

        $busy = [];
        for ($night = $first; $night <= $last; $night = $night->modify('+1 day')) {
            $leavesBefore = $at($night->modify('+1 day'), $open) < $start;                // the earliest departure, strictly before the start
            $arrivesAfter = $end !== null && $at($night, $close) >= $end;                 // the latest arrival, at or after the end
            if (!$leavesBefore && !$arrivesAfter) {
                $busy[] = $night;
            }
        }

        if ($busy === []) {
            $stays[] = ['pitch' => $w['pitch'], 'arrival' => $start, 'departure' => $end, 'frozen' => true];   // no busy night: only the moment it empties matters
            continue;
        }
        $lastBusy  = end($busy);
        $midnight  = $lastBusy->modify('+1 day')->format('Y-m-d') . ' 00:00:00';          // the busy nights end with the day after the last one
        $stays[] = [
            'pitch'     => $w['pitch'],
            'arrival'   => $busy[0]->format('Y-m-d') . ' 00:00:00',
            'departure' => $end === null ? null : max($end, $midnight),
            'frozen'    => true,
        ];
    }

    return $stays;
}

/**
 * From which time of day does each length bucket accept arrivals, on each day? (see the header)
 *
 * Only buckets the night rule left open are examined; a bucket already blocked for the whole day stays
 * blocked and gets no window. A bucket for which no pitch empties during reception hours (or whose
 * opening time lies after reception closes) is ADDED to the blocked list for that day.
 *
 * @param array[] $stays Each: pitch, arrival, departure ('YYYY-MM-DD HH:MM:SS'). Pitches outside 1-49 must already be removed.
 * @param array<string, array<int, true>> $occupancy From availabilityOccupancy().
 * @param array<string, int[]> $blocked From availabilityBlockedNights().
 * @param string $receptionStart globalAvailability.start, 'HH:MM'.
 * @param string $receptionEnd   globalAvailability.end, 'HH:MM'.
 * @param int|null $reserve Overflow pitches that must stay free (same meaning as in availabilityBlockedNights()); null = each bucket's own.
 * @param int[] $closed Pitches closed for good (availabilityClosedPitches), left out of the pools.
 * @return array{windows: array<string, array<int, string>>, blocked: array<string, int[]>}
 *         windows: day => [bucket index => 'HH:MM' opening time]; blocked: the input plus the new whole-day blocks.
 */
function availabilityArrivalWindows(
    array $stays,
    array $occupancy,
    array $blocked,
    string $receptionStart,
    string $receptionEnd,
    int $stepMinutes = AVAILABILITY_ARRIVAL_STEP_MINUTES,
    ?int $reserve = null,
    array $closed = []
): array {
    $startMin = availabilityMinutes($receptionStart);
    $endMin   = availabilityMinutes($receptionEnd);
    if ($startMin === null || $endMin === null || $startMin >= $endMin || $stepMinutes < 1) {
        return ['windows' => [], 'blocked' => $blocked];   // reception hours unknown or nonsense: no refinement
    }

    $buckets = availabilityBuckets($closed);
    $leaves  = availabilityDepartures($stays, array_keys($occupancy));
    $windows = [];

    foreach ($occupancy as $night => $taken) {
        foreach ($buckets as $index => $bucket) {
            if (in_array($index, $blocked[$night] ?? [], true)) {
                continue;   // the whole day is already blocked for this bucket
            }

            // For each pitch the bucket may use that is free on night $night: the minute from which it is
            // physically empty (0 = already empty at the start of the day). Own and overflow are kept apart
            // because the night rule treats them differently.
            $emptyFrom = ['own' => [], 'overflow' => []];
            foreach (['own', 'overflow'] as $kind) {
                foreach ($bucket[$kind] as $pitch) {
                    $from = $leaves[$night][$pitch] ?? 0;
                    // A pitch that empties after reception closes serves nobody that day.
                    if (!isset($taken[$pitch]) && $from <= $endMin) {
                        $emptyFrom[$kind][] = $from;
                    }
                }
            }
            $free = array_merge($emptyFrom['own'], $emptyFrom['overflow']);
            if ($free === []) {
                $blocked[$night][] = $index;
                continue;
            }

            // Walk the moments at which a pitch becomes empty, earliest first; the first moment that passes the
            // night rule's test (on the pitches empty at that moment) is the opening.
            $opens = null;
            $moments = array_unique($free);
            sort($moments);
            foreach ($moments as $moment) {
                $empty = fn (array $times): int => count(array_filter($times, fn (int $t): bool => $t <= $moment));
                if (!availabilityBucketBlocked($empty($emptyFrom['own']), $empty($emptyFrom['overflow']), $reserve ?? $bucket['reserve'])) {
                    $opens = $moment;
                    break;
                }
            }

            if ($opens === null) {
                $blocked[$night][] = $index;   // the night rule's test never passes while reception is open
                continue;
            }
            if ($opens <= $startMin) {
                continue;   // open when reception opens: no restriction
            }

            $opens = intdiv($opens + $stepMinutes - 1, $stepMinutes) * $stepMinutes;   // round UP to the step
            if ($opens > $endMin) {
                $blocked[$night][] = $index;
                continue;
            }
            $windows[$night][$index] = availabilityHm($opens);
        }
        if (isset($blocked[$night])) {
            sort($blocked[$night]);
        }
    }

    return ['windows' => $windows, 'blocked' => $blocked];
}

/** Minutes in a day: the "until" of a pitch nobody arrives on (nothing limits a departure). */
const AVAILABILITY_DAY_MINUTES = 24 * 60;

/**
 * When does each pitch get its NEXT guest, on each day? (the mirror of availabilityDepartures())
 *
 * Only the arrival DAY matters: a pitch whose next guest arrives on D at 15:30 is usable by whoever is there before 15:30.
 * If two stays arrive on the same pitch on the same day, the earlier arrival counts. The seconds are cut off (not rounded
 * up, unlike availabilityMinutes()): an arrival is never counted later than it is, so a limit is never looser than the truth.
 *
 * @param array[] $stays Each: pitch, arrival ('YYYY-MM-DD HH:MM:SS'), optionally frozen = true (a closed window, not a guest).
 * @param string[] $days 'YYYY-MM-DD' days to collect.
 * @param bool $frozen false: the arrivals of guests; true: the starts of frozen windows.
 * @return array<string, array<int, int>> day => [pitch => minutes since midnight of the earliest arrival]
 */
function availabilityArrivals(array $stays, array $days, bool $frozen = false): array
{
    $wanted   = array_flip($days);
    $arrivals = [];
    foreach ($stays as $stay) {
        if (!empty($stay['frozen']) !== $frozen) {
            continue;
        }
        $day  = availabilityDay($stay['arrival']);
        $time = availabilityMinutes(substr($stay['arrival'], 0, 16));   // 'YYYY-MM-DD HH:MM': no seconds
        if (!isset($wanted[$day]) || $time === null) {
            continue;
        }
        $arrivals[$day][$stay['pitch']] = min($arrivals[$day][$stay['pitch']] ?? $time, $time);
    }

    return $arrivals;
}

/**
 * Until which time of day may a stay of each length LEAVE, on each day? (the departure cut-off; see the header)
 *
 * The night rule counts pitches free on night N. It cannot see that a pitch free on night N may get its next guest on
 * day D = N+1 at 15:30: a stay sleeping night N on that pitch has to be gone by 15:30. Without this step the form
 * would accept a stay that leaves at 17:00 and the allocator would find two guests on one pitch.
 * (In the public form the departure time is the arrival time of the day, so the limit really is a limit on when the
 * guest arrives, and the form tells the guest so.)
 *
 * For every night N, every bucket the night rule leaves open, and D = N+1:
 *   1. each pitch the bucket may use that is free on night N gets an "until": the minute of its next arrival on D minus
 *      $marginMinutes (a late departure must not meet the next guest), or the end of the day when nobody arrives on it;
 *   2. walk the "until" values from the LATEST to the earliest. A departure at moment m can only use the pitches whose
 *      until is >= m (leaving exactly when the next guest arrives is fine). The first moment at which the night rule's own
 *      test passes on those pitches is the latest departure: `latest`;
 *   3. no limit when `latest` reaches reception closing (nobody can leave later), otherwise it is rounded DOWN to the
 *      step (the arrival window rounds UP: both err on the side of refusing, never of promising a pitch that is gone).
 *
 * The margin is for guests (a late guest, a late departure). A frozen window starts exactly when it says: no margin before it.
 * Arrivals before reception opens are ignored. None happens in real life; the stays made from frozen windows (see
 * availabilityWindowStays) start at 00:00 of their first busy night and the real start of the freeze is lost there,
 * so they are ignored too. Ignoring them never refuses a guest wrongly; it only leaves a frozen pitch to the allocator, as before this rule existed.
 *
 * @param array[] $stays Each: pitch, arrival, departure. Pitches outside the inventory must already be removed.
 * @param array<string, array<int, true>> $occupancy From availabilityOccupancy(): night => taken pitches.
 * @param array<string, int[]> $skipNights night => bucket indexes to leave alone because no stay can sleep that night
 *        (blocked by the night rule, by the manager, or deleted by the manager).
 * @param array<string, int[]> $skipDays day => bucket indexes whose DEPARTURE on that day the form already refuses (a whole-day length
 *        rule; NOT a date in arrivalDisabledDates, which only stops sleeping and arriving).
 * @param int|null $reserve Same meaning as in availabilityBlockedNights(); null = each bucket's own.
 * @param int[] $closed Pitches closed for good, left out of the pools.
 * @return array{limits: array<string, array<int, string>>, blocked: array<string, int[]>}
 *         limits: DAY of departure => [bucket index => latest departure 'HH:MM'];
 *         blocked: night => buckets for which not even a departure at opening is possible (the limit would fall before
 *         reception opens): the night is then really full for them, like a bucket whose arrival window never opens.
 */
function availabilityDepartureLimits(
    array $stays,
    array $occupancy,
    array $skipNights,
    array $skipDays,
    string $receptionStart,
    string $receptionEnd,
    int $stepMinutes = AVAILABILITY_ARRIVAL_STEP_MINUTES,
    ?int $reserve = null,
    array $closed = [],
    int $marginMinutes = AVAILABILITY_DEPARTURE_MARGIN_MINUTES
): array {
    $startMin = availabilityMinutes($receptionStart);
    $endMin   = availabilityMinutes($receptionEnd);
    if ($startMin === null || $endMin === null || $startMin >= $endMin || $stepMinutes < 1) {
        return ['limits' => [], 'blocked' => []];   // reception hours unknown or nonsense: no refinement
    }

    $buckets  = availabilityBuckets($closed);
    $dayAfter = fn (string $night): string => (new DateTimeImmutable($night))->modify('+1 day')->format('Y-m-d');
    $days     = array_map($dayAfter, array_keys($occupancy));
    $arrivals = availabilityArrivals($stays, $days);          // guests: the margin applies
    $windows  = availabilityArrivals($stays, $days, true);    // frozen windows: they start exactly when they say, no margin
    $limits   = $blocked = [];

    foreach ($occupancy as $night => $taken) {
        $day = $dayAfter($night);
        foreach ($buckets as $index => $bucket) {
            if (in_array($index, $skipNights[$night] ?? [], true) || in_array($index, $skipDays[$day] ?? [], true)) {
                continue;
            }

            // The "until" of every pitch of the bucket that is free on the night. Own and overflow stay apart: the night rule treats them differently.
            $until = ['own' => [], 'overflow' => []];
            foreach (['own', 'overflow'] as $kind) {
                foreach ($bucket[$kind] as $pitch) {
                    if (isset($taken[$pitch])) {
                        continue;
                    }
                    // No limit from an arrival before reception opens (the 00:00 start of a window's busy nights, see above) or after it closes (nobody arrives then).
                    $usable = fn (?int $minute): bool => $minute !== null && $minute >= $startMin && $minute <= $endMin;
                    $guest  = $usable($arrivals[$day][$pitch] ?? null) ? $arrivals[$day][$pitch] - max(0, $marginMinutes) : AVAILABILITY_DAY_MINUTES;
                    $frozenStart = $usable($windows[$day][$pitch] ?? null) ? $windows[$day][$pitch] : AVAILABILITY_DAY_MINUTES;
                    $until[$kind][] = min($guest, $frozenStart);
                }
            }
            $all = array_merge($until['own'], $until['overflow']);
            if ($all === []) {
                continue;
            }

            // Latest moment first: the first one that passes the night rule's test is the latest possible departure.
            $latest  = null;
            $moments = array_unique($all);
            rsort($moments);
            foreach ($moments as $moment) {
                $usable = fn (array $times): int => count(array_filter($times, fn (int $t): bool => $t >= $moment));
                if (!availabilityBucketBlocked($usable($until['own']), $usable($until['overflow']), $reserve ?? $bucket['reserve'])) {
                    $latest = $moment;
                    break;
                }
            }
            if ($latest === null || $latest >= $endMin) {
                continue;   // (null cannot happen for a night the night rule left open) / nobody leaves after reception closes
            }
            $latest = max(0, $latest);   // the margin may push it before midnight: the check below then blocks the night

            $latest = intdiv($latest, $stepMinutes) * $stepMinutes;   // round DOWN to the step
            if ($latest < $startMin) {
                $blocked[$night][] = $index;   // no departure is possible while reception is open: the night is full for this bucket
                continue;
            }
            $limits[$day][$index] = availabilityHm($latest);
        }
    }

    return ['limits' => $limits, 'blocked' => $blocked];
}

/**
 * The limits as the entries of "departureLimits" in config2.json: one per length option of each bucket and per day
 * (the form matches `length` exactly, like a length rule).
 *
 * @param array<string, array<int, string>> $limits From availabilityDepartureLimits(): day => [bucket index => 'HH:MM'].
 * @param array[] $buckets availabilityBuckets().
 * @return array<int, array{date: string, length: string, latest: string}> Sorted by date, then length.
 */
function availabilityDepartureRules(array $limits, array $buckets): array
{
    $rules = [];
    foreach ($limits as $day => $byBucket) {
        foreach ($byBucket as $index => $latest) {
            foreach ($buckets[$index]['lengths'] as $length) {
                $rules[] = ['date' => availabilityDmy($day), 'length' => $length, 'latest' => $latest];
            }
        }
    }
    usort($rules, fn (array $a, array $b): int => [configIso($a['date']), $a['length']] <=> [configIso($b['date']), $b['length']]);

    return $rules;
}

/** 'YYYY-MM-DD' -> 'DD/MM/YYYY' (the format of config2.json). */
function availabilityDmy(string $day): string
{
    return substr($day, 8, 2) . '/' . substr($day, 5, 2) . '/' . substr($day, 0, 4);
}

/**
 * The time window for "sleeps this night": starts one minute after reception closes and runs to
 * 23:59. Null when reception never closes (the entry then blocks the whole day).
 *
 * @return array{0: string, 1: string}|null [startTime, endTime]
 */
function availabilityNightWindow(?string $receptionEnd): ?array
{
    if ($receptionEnd === null || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $receptionEnd, $m) !== 1) {
        return null;
    }
    $minutes = (int) $m[1] * 60 + (int) $m[2] + 1;
    if ($minutes >= 24 * 60 - 1) {
        return null;   // nothing left between reception closing and 23:59
    }

    return [sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60), '23:59'];
}

/**
 * Turn the blocked nights into the "auto" section of config2.json.
 *
 * @param array<string, int[]> $blocked From availabilityBlockedNights().
 * @param string|null $receptionEnd globalAvailability.end ("19:30"), or null when unknown. Used only when $nightOnly.
 * @param bool $nightOnly true: add the night-only time window; false: whole-day entries.
 * @param array<string, array<int, string>> $windows From availabilityArrivalWindows(): day => [bucket index => opening 'HH:MM'].
 *        Each day with at least one window becomes ONE range for every length, from the latest opening to $receptionEnd.
 * @return array{arrivalDisabledDates: string[], lengthRestrictions: array[], arrivalTimeRestrictions?: array<string, array[]>}
 *         arrivalTimeRestrictions ("DD/MM/YYYY" => [{start, end}]) is present only when there is at least one.
 */
function availabilityCompile(array $blocked, ?string $receptionEnd, bool $nightOnly = AVAILABILITY_NIGHT_ONLY, array $windows = [], array $closed = []): array
{
    $buckets = availabilityBuckets($closed);
    $all     = count($buckets);
    $window  = $nightOnly ? availabilityNightWindow($receptionEnd) : null;   // null = the entry blocks the whole day

    $fullDates = [];
    $runs      = [];   // bucket index => list of [firstNight, lastNight]
    $previous  = null; // the night before, to detect consecutive runs
    $open      = [];   // bucket index => index in $runs[bucket] of the run still open

    foreach ($blocked as $night => $indexes) {
        $contiguous = $previous !== null && (new DateTimeImmutable($previous))->modify('+1 day')->format('Y-m-d') === $night;
        if (count($indexes) === $all) {
            $fullDates[] = availabilityDmy($night);
            $indexes = [];   // the whole date is blocked: no per-length entries needed
        }
        foreach ($buckets as $index => $_) {
            if (in_array($index, $indexes, true)) {
                if ($contiguous && isset($open[$index])) {
                    $runs[$index][$open[$index]][1] = $night;      // extend the open run
                } else {
                    $runs[$index][] = [$night, $night];            // start a new run
                    $open[$index] = array_key_last($runs[$index]);
                }
            } else {
                unset($open[$index]);                              // the run ends
            }
        }
        $previous = $night;
    }

    $entries = [];
    foreach ($runs as $index => $list) {
        foreach ($list as [$first, $last]) {
            foreach ($buckets[$index]['lengths'] as $length) {
                $entry = ['startDate' => availabilityDmy($first), 'endDate' => availabilityDmy($last), 'length' => $length];
                if ($window !== null) {
                    $entry['startTime'] = $window[0];
                    $entry['endTime']   = $window[1];
                }
                $entries[] = $entry;
            }
        }
    }
    $result = ['arrivalDisabledDates' => $fullDates, 'lengthRestrictions' => availabilitySortRules($entries)];

    // Arrival ranges: the form's arrivalTimeRestrictions is one list of allowed arrival times PER DATE, the same for
    // every length, so a day gets one range: from the moment the last open bucket opens until reception closes.
    // (Buckets blocked for the whole day are not in $windows: they are length entries above and need no time.)
    $ranges = [];
    foreach ($windows as $night => $byBucket) {
        if ($byBucket !== [] && $receptionEnd !== null) {
            $ranges[availabilityDmy($night)] = [['start' => max($byBucket), 'end' => $receptionEnd]];   // 'HH:MM' strings compare in time order
        }
    }
    if ($ranges !== []) {
        $result['arrivalTimeRestrictions'] = $ranges;
    }

    return $result;
}

/**
 * Stable order for readable diffs: by start date, then length, then start time (a whole-day rule has none).
 *
 * @param array[] $rules Length rules {startDate, endDate, length, startTime?, endTime?}.
 * @return array[]
 */
function availabilitySortRules(array $rules): array
{
    usort($rules, fn (array $a, array $b): int =>
        [configIso($a['startDate']), $a['length'], $a['startTime'] ?? '']
        <=> [configIso($b['startDate']), $b['length'], $b['startTime'] ?? '']);

    return $rules;
}

/**
 * Split each night's arrival windows into the part ALL lengths share and the part only some lengths wait for.
 *
 * Input, per night: which length buckets still wait and until when ($windows, 'HH:MM'), and which buckets are
 * closed all day anyway ($closedBuckets: they get a whole-day length rule or the date is disabled, so they say nothing
 * about the arrival hours).
 *
 * Example, night of 01/11: 5.0-5.8 m opens at 08:30 (no window at all), 7.6-8.0 m opens at 11:30.
 *   A bucket without a window is open from reception opening, so there is NOTHING in common: common = null.
 *   The 7.6-8.0 m bucket is the only one waiting: timed = [bucket => '11:30'].
 * Example, every open bucket waits (5.5 m until 10:00, 9 m until 12:00): common = '10:00' (nobody can arrive before),
 *   timed = only the 9 m bucket, until 12:00.
 *
 * @param array<string, array<int, string>> $windows night => [bucket index => opening 'HH:MM'] (availabilityArrivalWindows)
 * @param array<string, int[]> $closedBuckets night => bucket indexes closed for the whole day
 * @return array{common: array<string, ?string>, timed: array<string, array<int, string>>}
 *         common: night => earliest opening, set only when EVERY bucket that is not closed has a window (else null).
 *         timed:  night => [bucket index => opening] for the buckets that open later than `common` (all of them when null).
 */
function availabilitySplitWindows(array $windows, array $closedBuckets, int $bucketCount): array
{
    $common = [];
    $timed  = [];
    foreach ($windows as $night => $waiting) {
        if ($waiting === []) {
            continue;
        }
        $open   = array_diff(range(0, $bucketCount - 1), $closedBuckets[$night] ?? []);   // buckets that accept arrivals that day
        $allWait = array_diff($open, array_keys($waiting)) === [];                        // none of them is open from the start
        $first  = $allWait ? min($waiting) : null;                                        // 'HH:MM' strings compare in time order
        $common[$night] = $first;
        foreach ($waiting as $index => $opening) {
            if ($first === null || $opening > $first) {
                $timed[$night][$index] = $opening;
            }
        }
    }

    return ['common' => $common, 'timed' => $timed];
}

/**
 * Timed length rules for the buckets that open later than the others: one rule per length option of the bucket,
 * from reception opening to the bucket's opening time, on that one date (startDate = endDate: a timed rule never spans
 * several days, as in Blocco Date).
 *
 * How the public form reads such a rule (same test as dev/add_reservations.php, formRuleBlocks): a stay is refused when,
 * on a day of the range, it is on site at some moment inside [startTime, endTime]. A new arrival at 11:29 is refused
 * by a window ending 11:30; one at 11:30 is accepted. The form's test also touches a stay that merely departs or passes
 * through during the window (arrival-hours ranges do not): see README, "Per-length arrival hours".
 *
 * The manager can delete one of these lines in Blocco Date; it is then recorded in autoDismissed.lengths WITH times and
 * the engine does not write a timed rule for that length on those dates again, whatever the hours become.
 *
 * @param array<string, array<int, string>> $timed From availabilitySplitWindows(): night => [bucket index => opening].
 * @param array[] $buckets availabilityBuckets().
 * @param array $manual The hand-made part of config2.json (only autoDismissed is read).
 * @return array[] Length rules with startTime/endTime.
 */
function availabilityTimedRules(array $timed, array $buckets, string $receptionStart, array $manual = []): array
{
    $dismissed = [];
    foreach (is_array($manual['autoDismissed']['lengths'] ?? null) ? $manual['autoDismissed']['lengths'] : [] as $d) {
        if (!empty($d['startTime'])) {   // a whole-day dismissal says nothing about timed rules
            $dismissed[] = ['length' => $d['length'], 'from' => configIso($d['startDate']), 'to' => configIso($d['endDate'])];
        }
    }
    $isDismissed = function (string $length, string $night) use ($dismissed): bool {
        foreach ($dismissed as $d) {
            if ($d['length'] === $length && $d['from'] <= $night && $d['to'] >= $night) {
                return true;
            }
        }

        return false;
    };

    // One rule per length and per date: hours belong to a single day (the same principle as Blocco Date, where the clock
    // is offered only when start and end date coincide), so consecutive dates are NOT merged into one range.
    $rules = [];
    ksort($timed);
    foreach ($timed as $night => $byBucket) {
        foreach ($byBucket as $index => $opening) {
            foreach ($buckets[$index]['lengths'] as $length) {
                if (!$isDismissed($length, $night)) {
                    $rules[] = ['startDate' => availabilityDmy($night), 'endDate' => availabilityDmy($night), 'length' => $length,
                                'startTime' => $receptionStart, 'endTime' => $opening];
                }
            }
        }
    }

    return availabilitySortRules($rules);
}

/**
 * What the manager's own settings already cover, night by night, so the engine writes only what is still missing.
 *
 * "hand" per night = buckets the manager has blocked for the whole day:
 *   - every bucket when the date is in the manager's arrivalDisabledDates (for a stay, such a date counts as full);
 *   - a bucket when ALL its lengths have one of the manager's whole-day length rules (no times) over that night.
 *     Timed length rules are ignored: they are not whole-day blocks.
 * "dismissed*" = what the manager deleted from the automatic blocks (the manual key autoDismissed):
 *   dates / hours per night, and per night the buckets whose lengths are ALL dismissed.
 *
 * @param array $manual The hand-made part of config2.json (every top-level key except "auto").
 * @param string[] $nights 'YYYY-MM-DD'.
 * @return array{hand: array<string, int[]>, dismissedDates: array<string, true>, dismissedHours: array<string, true>, dismissedBuckets: array<string, int[]>}
 */
function availabilityManualCover(array $manual, array $nights, array $closed = []): array
{
    $buckets   = availabilityBuckets($closed);
    $dismissed = is_array($manual['autoDismissed'] ?? null) ? $manual['autoDismissed'] : [];
    $isoSet = fn (array $dmys): array => array_fill_keys(array_map('configIso', array_filter($dmys, 'is_string')), true);

    $disabled        = $isoSet(is_array($manual['arrivalDisabledDates'] ?? null) ? $manual['arrivalDisabledDates'] : []);
    $dismissedDates  = $isoSet($dismissed['dates'] ?? []);
    $dismissedHours  = $isoSet($dismissed['hours'] ?? []);

    // Does any rule of $rules (no times) with this length cover the night?
    $covers = function (array $rules, string $length, string $night): bool {
        foreach ($rules as $r) {
            if (($r['length'] ?? null) === $length && empty($r['startTime']) && empty($r['endTime'])
                && configIso($r['startDate']) <= $night && configIso($r['endDate']) >= $night) {
                return true;
            }
        }

        return false;
    };
    // Same, for what the manager DELETED from the automatic blocks. A whole-day block is recorded without times. A NIGHT entry (the
    // engine's default since 29/11/2026: a window that starts after reception closes and ends at 23:59) is recorded WITH its times, and
    // no arrival-hours window ends at 23:59 (they end at a length's opening time, before reception closes): so a deleted line that ends
    // at 23:59 is a deleted night block. Without this the engine would write it again at its next run.
    $coversDismissed = function (array $rules, string $length, string $night): bool {
        foreach ($rules as $r) {
            $wholeDay    = empty($r['startTime']) && empty($r['endTime']);
            $nightWindow = ($r['endTime'] ?? null) === '23:59';
            if (($r['length'] ?? null) === $length && ($wholeDay || $nightWindow)
                && configIso($r['startDate']) <= $night && configIso($r['endDate']) >= $night) {
                return true;
            }
        }

        return false;
    };
    $manualRules    = is_array($manual['lengthRestrictions'] ?? null) ? $manual['lengthRestrictions'] : [];
    $dismissedRules = is_array($dismissed['lengths'] ?? null) ? $dismissed['lengths'] : [];

    $hand = $handLengths = $dismissedBuckets = [];
    foreach ($nights as $night) {
        $hand[$night] = $handLengths[$night] = $dismissedBuckets[$night] = [];
        foreach ($buckets as $index => $bucket) {
            $byRules = true;   // every length of the bucket has a whole-day length rule of the manager's over the night
            foreach ($bucket['lengths'] as $length) {
                $byRules = $byRules && $covers($manualRules, $length, $night);
            }
            if ($byRules) {
                $handLengths[$night][] = $index;
            }
            if (isset($disabled[$night]) || $byRules) {
                $hand[$night][] = $index;
            }
            $allDismissed = true;
            foreach ($bucket['lengths'] as $length) {
                $allDismissed = $allDismissed && $coversDismissed($dismissedRules, $length, $night);
            }
            if ($allDismissed) {
                $dismissedBuckets[$night][] = $index;
            }
        }
    }

    return ['hand' => $hand, 'handLengths' => $handLengths, 'dismissedDates' => $dismissedDates, 'dismissedHours' => $dismissedHours, 'dismissedBuckets' => $dismissedBuckets];
}

/**
 * Everything in one call: stays in, "auto" section out (without updatedAt; the caller stamps it).
 *
 * @param array[] $stays Each: pitch, arrival, departure. Pitches outside 1-49 are ignored.
 * @param string $today 'YYYY-MM-DD': the first night evaluated.
 * @param string|null $receptionStart globalAvailability.start ("09:15"). With $receptionEnd it switches on the arrival
 *        hours; leave it null (the default) and only the night rule applies, as before.
 * @param array $manual The hand-made part of config2.json. The engine reads it only to skip what the manager already
 *        has or has deleted from the automatic blocks; it is never changed. Empty (the default) = ignore the manager's settings.
 *
 *        Skipped when the manager's setting already does the job:
 *          - a night the manager disabled (arrivalDisabledDates), or a length the manager blocked for the whole day: no automatic entry;
 *          - anything listed in autoDismissed;
 *          - arrival hours, when the manager's own range for the date is at least as strict as the engine's: nothing is written.
 *        Arrival hours, the one exception (guests extended their stay, so the space comes LATER than the manager allowed):
 *          the engine takes the manager's range over. It writes the stricter range (the manager's range cut at the engine's opening time)
 *          into "arrivalTimeRestrictions" and records the manager's original in "arrivalFloors"; the caller then removes the manager's
 *          range from the hand-made part in the same save (configSaveAuto). Never the other way round: an engine
 *          opening EARLIER than the manager's range changes nothing.
 * @param array $floors "arrivalFloors" of the previous run's "auto" (date => the manager's original ranges). While a date is in it
 *        and the manager has no range of their own for it, the engine keeps the entry alive and never lets it go earlier than the
 *        original: when the space comes back the entry returns to the manager's original range and stays there (the manager can delete it
 *        with the cross in Blocco Date, which also clears the record).
 * @param int[] $closed Pitches closed for good by permanent freezes (availabilityClosedPitches): not part of any pool.
 *
 * @return array{arrivalDisabledDates: string[], lengthRestrictions: array[], arrivalTimeRestrictions?: array, arrivalFloors?: array, lengthPools?: array, departureLimits?: array}
 *         lengthPools is present only when some length is scarce on some night (see "The third output").
 *         departureLimits is present only when some pitch free tonight is taken by an arrival tomorrow (see "The fourth output").
 */
function availabilityFromStays(array $stays, string $today, ?string $receptionEnd, int $nights = AVAILABILITY_HORIZON_NIGHTS, bool $nightOnly = AVAILABILITY_NIGHT_ONLY, ?string $receptionStart = null, array $manual = [], array $floors = [], array $closed = []): array
{
    $inventory = pitchInventory();
    $stays = array_values(array_filter($stays, fn (array $s): bool => isset($inventory[$s['pitch']])));

    $occupancy  = availabilityOccupancy($stays, $today, $nights);
    $nightRule  = availabilityBlockedNights($occupancy, null, $closed);
    $cover      = availabilityManualCover($manual, array_keys($occupancy), $closed);

    // Buckets the arrival-hours step must leave alone: blocked by the night rule or by the manager.
    $skip = [];
    foreach ($nightRule as $night => $indexes) {
        $skip[$night] = array_values(array_unique(array_merge($indexes, $cover['hand'][$night])));
    }

    $windows = [];
    $blocked = $nightRule;
    if ($receptionStart !== null && $receptionEnd !== null) {
        $result  = availabilityArrivalWindows($stays, $occupancy, $skip, $receptionStart, $receptionEnd, closed: $closed);
        $windows = $result['windows'];
        foreach ($result['blocked'] as $night => $indexes) {   // the buckets the hours step blocked for the whole day
            $blocked[$night] = array_values(array_unique(array_merge($blocked[$night], array_diff($indexes, $skip[$night]))));
        }
    }

    // What the engine will actually write: not what the manager already blocks, not what the manager deleted. A function, because the departure
    // step below needs the same answer BEFORE it is final.
    $all = count(availabilityBuckets($closed));
    $toWrite = function (array $blocked) use ($cover, $all): array {
        foreach ($blocked as $night => $indexes) {
            $indexes = array_values(array_diff($indexes, $cover['hand'][$night]));
            if (count($indexes) === $all && isset($cover['dismissedDates'][$night])) {
                $indexes = [];   // the manager deleted "date full": no date entry, no length entries
            }
            $blocked[$night] = array_values(array_diff($indexes, $cover['dismissedBuckets'][$night]));
        }

        return $blocked;
    };

    // ── Departure cut-off: a pitch free tonight may get its next guest tomorrow at 15:30 (see availabilityDepartureLimits). ──
    // Left alone: buckets for which no stay can sleep the night (night rule, hours step, the manager's blocks, the manager's deletions) and buckets whose
    // DEPARTURE on the day the form already refuses: a whole-day LENGTH rule (the manager's always; the engine's unless AVAILABILITY_NIGHT_ONLY).
    // A date that is full for EVERY length is not a length rule but an entry of arrivalDisabledDates (the manager's or the engine's), and the form
    // lets a guest LEAVE on such a date (it is not a night of the stay): there the limit is exactly what protects the pitch.
    $departureLimits = [];
    if ($receptionStart !== null && $receptionEnd !== null) {
        $everyBucket = array_keys(availabilityBuckets($closed));
        $written     = $toWrite($blocked);
        $skipNights  = $skipDays = [];
        foreach (array_keys($occupancy) as $night) {   // the same date is a night (for sleeping) and a day (for leaving)
            $skipNights[$night] = array_values(array_unique(array_merge(
                $blocked[$night],
                $cover['hand'][$night],
                $cover['dismissedBuckets'][$night],
                isset($cover['dismissedDates'][$night]) ? $everyBucket : []
            )));
            $engineLengths = (!$nightOnly && count($written[$night]) !== $all) ? $written[$night] : [];   // a full date is a date entry, not a length rule
            $skipDays[$night] = array_values(array_unique(array_merge($cover['handLengths'][$night], $engineLengths)));
        }
        $departures      = availabilityDepartureLimits($stays, $occupancy, $skipNights, $skipDays, $receptionStart, $receptionEnd, closed: $closed);
        $departureLimits = $departures['limits'];
        foreach ($departures['blocked'] as $night => $indexes) {   // rare: not even a departure at opening is possible
            $blocked[$night] = array_values(array_unique(array_merge($blocked[$night], $indexes)));
            sort($blocked[$night]);
        }
    }
    $blocked = $toWrite($blocked);

    // ── Arrival hours, split in two (see availabilitySplitWindows): ──
    //   • the part EVERY length has in common (the earliest opening of the day) stays a date-wide arrival range;
    //   • a length class that opens later than that gets its own timed length rule, so the other lengths are not held back.
    $bucketCount = count(availabilityBuckets($closed));
    $closedBuckets = [];   // night => bucket indexes that are closed all day, by the engine or by the manager
    foreach ($blocked as $night => $indexes) {
        $closedBuckets[$night] = array_values(array_unique(array_merge($indexes, $cover['hand'][$night] ?? [])));
    }
    $split = availabilitySplitWindows($windows, $closedBuckets, $bucketCount);
    $timedRules = $receptionStart === null ? [] : availabilityTimedRules($split['timed'], availabilityBuckets($closed), $receptionStart, $manual);

    // ── Arrival hours: one range per date, decided against the manager's range (or the record of the manager's original) ──
    $normalise = fn (mixed $ranges): array => is_array($ranges)
        ? array_map(fn (array $r): array => ['start' => $r['start'], 'end' => $r['end']], array_values($ranges)) : [];
    $ranges = $recorded = [];
    foreach (array_keys($occupancy) as $night) {
        $dmy = configDmy($night);
        if (isset($cover['dismissedHours'][$night])) {
            continue;   // the manager deleted the automatic hours of this date: nothing is written, nothing is remembered
        }
        $byHand = $normalise($manual['arrivalTimeRestrictions'][$dmy] ?? []);
        $floor  = $byHand === [] ? $normalise($floors[$dmy] ?? []) : [];   // the original, only while the manager has no range of their own
        $base   = $byHand !== [] ? $byHand : $floor;
        $engine = ($split['common'][$night] ?? null) !== null ? [['start' => $split['common'][$night], 'end' => $receptionEnd]] : null;

        if ($base === []) {
            if ($engine !== null) {
                $ranges[$dmy] = $engine;   // nobody set anything for this date: the engine's range as it is
            }
            continue;
        }

        $stricter = $engine === null ? $base : configIntersectRanges($base, $engine);
        if ($stricter === $base) {
            if ($floor !== []) {
                $ranges[$dmy] = $base;     // an entry the engine took over earlier: it stays as the manager originally set it
                $recorded[$dmy] = $floor;
            }
            continue;                      // the manager's own range is already at least as strict: nothing to write
        }
        if ($stricter === [] && $byHand !== []) {
            $ranges[$dmy] = $engine;       // nothing of the manager's range survives: leave the manager's alone, the merged view disables the date
            continue;
        }
        // The engine is stricter: the space comes later than the manager allowed. Move FORWARD (never earlier than the original).
        $ranges[$dmy]   = $stricter === [] ? $engine : $stricter;
        $recorded[$dmy] = $base;
    }

    $result = availabilityCompile($blocked, $receptionEnd, $nightOnly, closed: $closed);
    if ($timedRules !== []) {
        // The store refuses an "auto" section with more than CONFIG_MAX_AUTO_RULES length rules, and a refused save would stop ALL
        // automatic blocking. Whole-day blocks come first; timed rules take the room left, nearest dates first (they are sorted by
        // date). The rules dropped are the farthest in the future: every run evaluates them again as their date comes closer.
        $room = max(0, CONFIG_MAX_AUTO_RULES - count($result['lengthRestrictions']));
        $result['lengthRestrictions'] = availabilitySortRules(array_merge($result['lengthRestrictions'], array_slice($timedRules, 0, $room)));
    }
    if ($ranges !== []) {
        $result['arrivalTimeRestrictions'] = $ranges;
    }
    if ($recorded !== []) {
        $result['arrivalFloors'] = $recorded;
    }
    $departureRules = availabilityDepartureRules($departureLimits, availabilityBuckets($closed));
    if ($departureRules !== []) {
        // Nearest dates first (the rules are sorted by date): a refused save would stop ALL automatic blocking, so the store's cap is never exceeded.
        $result['departureLimits'] = array_slice($departureRules, 0, CONFIG_MAX_DEPARTURE_LIMITS);
    }

    // Free pitches per pool, for group bookings (see "The third output"). A night where the manager deleted an automatic
    // block (or the "date full" entry) is left out: the form must not refuse what the manager chose to open.
    $skipNights = [];
    foreach (array_keys($occupancy) as $night) {
        if ($cover['dismissedBuckets'][$night] !== [] || isset($cover['dismissedDates'][$night])) {
            $skipNights[] = $night;
        }
    }
    $pools = availabilityPoolsSection($occupancy, $closed, $skipNights);
    if ($pools !== null) {
        $result['lengthPools'] = $pools;
    }

    return $result;
}
