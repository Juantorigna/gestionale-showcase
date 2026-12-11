<?php
declare(strict_types=1);

// ============================================================
//  pitch_rules.php — Pure business rules for pitch assignment
//  Location : app/includes/pitch_rules.php
//
//  "Pure" means: these functions only take values and return
//  values. No database, no HTTP, no session, no output. That
//  makes them easy to test from the command line (see
//  tests/pitch_rules_test.php) and safe to reuse from any caller.
//
//  Rules are documented in docs/auto_piazzola_rules.md.
//
//  Provides:
//    • effectiveLengthTenths()  — R1, the declared length in tenths of a metre (never rounded up)
//    • isPowerVehicle()         — more than 4 A?
//    • stayIntervalsOverlap()   — do two stays collide on one pitch?
// ============================================================

/**
 * Length used for allocation and availability, in tenths of a metre.
 *
 * Rule R1 (manager's decision of 26/11/2026): the length the client declared is FINAL. The engine adds
 * nothing to it: a 7.0 m vehicle is a 7.0 m vehicle, so it fits a 7.0 m pitch. (Before, the length was
 * rounded up to cover bike racks and 7.0 m became 7.5 m. That is gone; the "one size up" safety margin now
 * lives in the availability rule, which keeps the last next-size pitch back: see pitch_availability.php.)
 *
 * Why tenths of a metre (integers) and not floats:
 *   `Lunghezza` is a MySQL FLOAT. Binary floating point cannot store
 *   6.4 exactly (it becomes ~6.4000001), so a test like `$l <= 6.4`
 *   can give the wrong answer. Rounding once to an integer (6.4 -> 64)
 *   and doing all comparisons on integers is exact. This `round()` only removes the
 *   floating-point noise; it is not the old rounding up to the next half metre.
 *
 * The stored `Lunghezza` is never modified.
 *
 * @param float|null $declaredLength Length in metres as stored, or null.
 * @return int|null Length in tenths (e.g. 65 = 6.5 m);
 *                  null when the length is missing or not positive.
 */
function effectiveLengthTenths(?float $declaredLength): ?int
{
    // Missing or zero length: the engine must not guess. The caller
    // logs "no length" and leaves the reservation unassigned.
    if ($declaredLength === null || $declaredLength <= 0.0) {
        return null;
    }

    return (int) round($declaredLength * 10);
}

/**
 * Is this a "power vehicle": one drawing more than 4 A?
 *
 * `Corrente` is stored as text (VARCHAR) and may be empty. The public form
 * sends 4, 7 or 10; staff can enter 4 to 16. Empty or non-numeric counts as
 * 4 A, i.e. not a power vehicle.
 */
function isPowerVehicle(int|string|null $corrente): bool
{
    if ($corrente === null || !is_numeric($corrente)) {
        return false;
    }

    return (int) $corrente > 4;
}

/**
 * Do two stays occupy the same pitch at the same time?
 *
 * Each stay is a half-open interval [arrival, departure): the arrival
 * moment is included, the departure moment is not. Two stays collide when
 *     A.arrival < B.departure  AND  B.arrival < A.departure
 * A guest leaving at 10:00 and another arriving at 14:00 do NOT collide.
 *
 * Dates are compared as 'YYYY-MM-DD HH:MM:SS' strings, the format MySQL
 * returns for DATETIME. In that format alphabetical order equals
 * chronological order, so plain string comparison is correct.
 * A null departure means "no end" (stanziali, rimessaggi).
 *
 * @param string      $arrivalA   Arrival of stay A.
 * @param string|null $departureA Departure of stay A, null = open-ended.
 * @param string      $arrivalB   Arrival of stay B.
 * @param string|null $departureB Departure of stay B, null = open-ended.
 */
function stayIntervalsOverlap(
    string $arrivalA,
    ?string $departureA,
    string $arrivalB,
    ?string $departureB
): bool {
    // Far-future sentinel standing in for "never leaves".
    $endA = $departureA ?? '9999-12-31 23:59:59';
    $endB = $departureB ?? '9999-12-31 23:59:59';

    return $arrivalA < $endB && $arrivalB < $endA;
}
