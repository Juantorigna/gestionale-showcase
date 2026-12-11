<?php
declare(strict_types=1);

// ============================================================
//  pitch_eligibility.php — May this vehicle use this pitch?
//  Location : app/includes/pitch_eligibility.php
//
//  Pure rules (rules R2). Answers only the STATIC question: do
//  length, protection and level allow the pair? Whether the pitch
//  is free in time is a different question, answered with
//  stayIntervalsOverlap() in pitch_rules.php. Keeping the two apart
//  means each can be tested alone.
//
//  THE OVERFLOW EXCEPTION (manager's decision): a 7.2 or 7.4 m vehicle may also use the 9 m pitches, but only when no
//  7.5 m pitch is free for it. Eligibility answers the STATIC half ("may this pair ever happen?") when asked with
//  $withException = true; the DYNAMIC half ("only when the 7.5 m pitches are full") is the allocator's job
//  (pitch_allocator.php, second pass) and the availability rule's (the 9 m pitches are overflow for 7.2-7.4 m,
//  with the usual reserve of one pitch). Without the flag (the default) the strict rule of R2 applies.
//
//  Provides:
//    • pitchOverflowException() — is this pair the manager's exception (7.2/7.4 m on a 9 m pitch)?
//    • pitchEligibilityReason() — one vehicle, one pitch, with the reason
//    • pitchIsEligible()  — the same as a plain yes/no
//    • eligiblePitches()  — every pitch a vehicle may use
// ============================================================

require_once __DIR__ . '/pitch_inventory.php';

/** Vehicle lengths (tenths of a metre) that may use the 9 m pitches when no 7.5 m pitch is free: 7.2 and 7.4 m, no other. */
const OVERFLOW_EXCEPTION_LENGTHS = [72, 74];

/** Length (tenths) of the pitches the exception opens: the 9 m ones. Pitch 44 (7.5 m, protected) is NOT opened. */
const OVERFLOW_EXCEPTION_PITCH_LENGTH = 90;

/**
 * Is this vehicle-pitch pair the manager's exception: a 7.2 or 7.4 m vehicle on a protected 9 m pitch?
 * It says only that the pair is the exception, not that it is allowed right now (that needs every 7.5 m pitch busy).
 */
function pitchOverflowException(int $effectiveTenths, int $pitch): bool
{
    $inventory = pitchInventory();

    return in_array($effectiveTenths, OVERFLOW_EXCEPTION_LENGTHS, true)
        && isset($inventory[$pitch])
        && $inventory[$pitch]['protected']
        && $inventory[$pitch]['length'] === OVERFLOW_EXCEPTION_PITCH_LENGTH;
}

/**
 * Why a pitch is, or is not, eligible for a vehicle. Single source of truth
 * for the rules: pitchIsEligible() below only asks this function whether the
 * answer is "eligible", so the yes/no and the explanation can never disagree.
 *
 * Checks, in order. The first failing check decides:
 *   1. The pitch exists.
 *   2. The pitch is long enough.
 *   3. A protected pitch is used only by vehicles of 7.5 m or more (one exception, when $withException is true:
 *      7.2 and 7.4 m vehicles on the 9 m pitches, see the file header).
 *   4. A general pitch (4, 13, 26, 39) is open to everything that fits.
 *   5. Otherwise the pitch may be at most 1 level above the vehicle's own
 *      level; 2 levels when the vehicle is a power vehicle and the pitch is
 *      a power-priority pitch.
 *
 * @param int  $effectiveTenths Result of effectiveLengthTenths().
 * @param bool $isPower         True when Corrente is above 4 A.
 * @param int  $pitch           Pitch number 1-49.
 * @param bool $withException   Count the 7.2/7.4 m exception on the 9 m pitches as eligible (default: strict rule).
 * @return array{eligible: bool, reason: string}
 */
function pitchEligibilityReason(int $effectiveTenths, bool $isPower, int $pitch, bool $withException = false): array
{
    $inventory = pitchInventory();
    if (!isset($inventory[$pitch])) {
        return ['eligible' => false, 'reason' => 'unknown pitch'];
    }
    $p = $inventory[$pitch];

    if ($p['length'] < $effectiveTenths) {
        return ['eligible' => false, 'reason' => 'too short'];
    }
    if ($p['protected'] && $effectiveTenths < 75 && !($withException && pitchOverflowException($effectiveTenths, $pitch))) {
        return ['eligible' => false, 'reason' => 'protected: 7.5 m and above only'];
    }
    if ($p['general']) {
        return ['eligible' => true, 'reason' => 'general pitch: any vehicle that fits'];
    }

    $ownLevel = vehicleLevel($effectiveTenths);
    if ($ownLevel === null) {
        return ['eligible' => false, 'reason' => 'too short'];   // safety net
    }

    $allowance = ($isPower && $p['power']) ? 2 : 1;
    $levelsUp  = $p['level'] - $ownLevel;

    if ($levelsUp > $allowance) {
        return ['eligible' => false, 'reason' => "{$levelsUp} levels up, only {$allowance} allowed"];
    }

    return ['eligible' => true, 'reason' => "{$levelsUp} level(s) up, {$allowance} allowed"];
}

/**
 * May a vehicle of this effective length use this pitch? Yes/no version of
 * pitchEligibilityReason().
 */
function pitchIsEligible(int $effectiveTenths, bool $isPower, int $pitch, bool $withException = false): bool
{
    return pitchEligibilityReason($effectiveTenths, $isPower, $pitch, $withException)['eligible'];
}

/**
 * Every pitch a vehicle may use, in pitch number order.
 *
 * @return int[]
 */
function eligiblePitches(int $effectiveTenths, bool $isPower, bool $withException = false): array
{
    $result = [];
    foreach (array_keys(pitchInventory()) as $pitch) {
        if (pitchIsEligible($effectiveTenths, $isPower, $pitch, $withException)) {
            $result[] = $pitch;
        }
    }

    return $result;
}
