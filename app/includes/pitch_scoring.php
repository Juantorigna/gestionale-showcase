<?php
declare(strict_types=1);

// ============================================================
//  pitch_scoring.php — How to rank the eligible pitches
//  Location : app/includes/pitch_scoring.php
//
//  Pure rules (rules R5). Eligibility (pitch_eligibility.php) says which
//  pitches are ALLOWED. Scoring says which allowed pitch is BEST.
//
//  Each candidate pitch gets a "score": a list of numbers where smaller is
//  better, compared left to right (like words in a dictionary: the first
//  number decides, the second only breaks a tie in the first, and so on).
//  That is the manager's strict priority order:
//
//    0  power tier        0 = priority pitch for a power vehicle (or any
//                             pitch for a non-power vehicle)
//                         1 = other pitch, no panel conflict
//                         2 = other pitch, shares a panel with another
//                             power vehicle
//    1  group distance    summed distance to same-group vehicles already
//                         placed (0 when the group has no one placed yet).
//                         One person who booked several vehicles must be
//                         beside them: this outranks length fit, so a 9 m
//                         pitch next to the mate beats a 7.5 m pitch far away
//    2  levels up         how many length levels above the vehicle's own
//    3  slack             pitch length minus effective length (best fit)
//    4  street rank       steps from the far end of the pitch's column
//                         (0 = the furthest pitch from the street)
//    5  pitch number      final tie-break, so results are repeatable
//
//  Provides:
//    • pitchDistance()        — steps between two pitches
//    • pitchPanelGroups()     — pitches sharing a panel (data still missing)
//    • panelConflict()        — does a pitch share a panel with a busy one?
//    • stayNights()           — nights between arrival and departure
//    • pitchScore()           — the score list for one candidate
//    • compareScores()        — dictionary-order comparison
// ============================================================

require_once __DIR__ . '/pitch_eligibility.php';

/**
 * Steps between two pitches along the neighbour relation (1 = side by side).
 * Breadth-first search from the first pitch; the whole table is built once.
 *
 * @return int Number of steps; a large number when they are not connected.
 */
function pitchDistance(int $a, int $b): int
{
    static $table = null;
    if ($table === null) {
        $table = [];
        foreach (array_keys(pitchInventory()) as $start) {
            $dist  = [$start => 0];
            $queue = [$start];
            while ($queue !== []) {
                $current = array_shift($queue);
                foreach (pitchNeighbours($current) as $next) {
                    if (!isset($dist[$next])) {
                        $dist[$next] = $dist[$current] + 1;
                        $queue[]     = $next;
                    }
                }
            }
            $table[$start] = $dist;
        }
    }

    return $table[$a][$b] ?? 99;
}

/**
 * Groups of pitches that share one electrical panel. Power-priority pitches
 * have their own socket and never appear here.
 *
 * DATA MISSING: the manager has not yet listed the groups (open question A in
 * docs/auto_piazzola_rules.md). Until then the list is empty and the spacing
 * rule has no effect. Example of the format, for column D:
 *     [[19, 20, 21, 22], [23, 24, 25]]
 *
 * @return int[][]
 */
function pitchPanelGroups(): array
{
    return [];
}

/**
 * Would placing a power vehicle on $pitch share a panel with a power vehicle
 * already on one of $busyPowerPitches?
 *
 * @param int[]   $busyPowerPitches Pitches holding an overlapping power stay.
 * @param int[][]|null $groups      Panel groups; null = pitchPanelGroups().
 */
function panelConflict(int $pitch, array $busyPowerPitches, ?array $groups = null): bool
{
    foreach ($groups ?? pitchPanelGroups() as $group) {
        if (in_array($pitch, $group, true) && array_intersect($group, $busyPowerPitches) !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Number of nights of a stay: whole calendar days between the arrival date
 * and the departure date, ignoring the time of day (as the public form does).
 *
 * @param string $arrival   'YYYY-MM-DD HH:MM:SS'
 * @param string $departure 'YYYY-MM-DD HH:MM:SS'
 */
function stayNights(string $arrival, string $departure): int
{
    $a = new DateTimeImmutable(substr($arrival, 0, 10));
    $d = new DateTimeImmutable(substr($departure, 0, 10));

    return max(0, (int) $a->diff($d)->format('%r%a'));
}

/**
 * Score of one candidate pitch for one vehicle. Smaller is better.
 *
 * @param int   $effectiveTenths   Vehicle effective length.
 * @param bool  $isPower           Power vehicle?
 * @param int   $pitch             Candidate pitch (already known eligible).
 * @param int[] $groupPitches      Pitches of same-group vehicles placed so far.
 * @param bool  $panelBusy         Result of panelConflict() for this pitch.
 * @return int[] Six numbers, see the file header.
 */
function pitchScore(int $effectiveTenths, bool $isPower, int $pitch, array $groupPitches, bool $panelBusy): array
{
    $inventory = pitchInventory();
    $p         = $inventory[$pitch];

    // 0. Power tier. Non-power vehicles have no preference here.
    $powerTier = 0;
    if ($isPower && !$p['power']) {
        $powerTier = $panelBusy ? 2 : 1;
    }

    // 1. Distance to same-group vehicles already placed. Pitches in another
    //    area of the campsite count 99 each, so they lose to any reachable one.
    $groupDistance = 0;
    foreach ($groupPitches as $other) {
        $groupDistance += pitchDistance($pitch, $other);
    }

    // 2. Levels up from the vehicle's own level.
    $levelsUp = $p['level'] - (vehicleLevel($effectiveTenths) ?? 0);

    // 3. Slack: wasted length. Prefers the 6.5 m pitch over the 6.8 m one
    //    for a 6.5 m vehicle ("shortest accommodating pitch").
    $slack = $p['length'] - $effectiveTenths;

    // 4. Street rank: 0 for the bottom pitch of a column, larger toward the
    //    street. No preference between columns: equal ranks tie.
    $columnLength = count(pitchColumns()[$p['column']]);
    $streetRank   = $columnLength - 1 - $p['row'];

    return [$powerTier, $groupDistance, $levelsUp, $slack, $streetRank, $pitch];
}

/** Dictionary-order comparison of two scores, for usort(). */
function compareScores(array $a, array $b): int
{
    foreach ($a as $i => $value) {
        if ($value !== $b[$i]) {
            return $value <=> $b[$i];
        }
    }

    return 0;
}
