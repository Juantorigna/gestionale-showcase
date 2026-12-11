<?php
declare(strict_types=1);

// ============================================================
//  pitch_inventory.php — Static facts about the 49 pitches
//  Location : app/includes/pitch_inventory.php
//
//  Pure data plus lookups. No database, no HTTP, no output.
//  Why a file and not a database table: these facts change
//  perhaps once a year, and a PHP array is versioned in git,
//  testable from the command line, and cannot be altered by a
//  bad query. Rules using this data: docs/auto_piazzola_rules.md.
//
//  The pitch lengths are a copy of PITCH_CONFIG in
//  main/js/mappa.js. If one changes, change the other.
//
//  Provides:
//    • pitchInventory()    — facts per pitch number
//    • pitchNeighbours()   — pitches beside a given pitch
//    • vehicleLevel()      — length level of a vehicle
// ============================================================

/**
 * Length "levels" (rules R2). A level groups pitch classes that count as one
 * step up. The 6.5 m and 6.8 m pitches share level 2.
 *
 * Keys are pitch lengths in TENTHS of a metre (65 = 6.5 m) for the same
 * reason as in pitch_rules.php: integers compare exactly, floats do not.
 */
const LENGTH_LEVELS = [
    55 => 0,
    60 => 1,
    65 => 2,
    68 => 2,
    70 => 3,
    75 => 4,
    90 => 5,
];

/**
 * Pitch length in tenths of a metre, per pitch number.
 * "Length" is the longest vehicle the pitch can hold, as declared by the client (rules R1: never rounded up).
 */
const PITCH_LENGTHS = [
     1 => 90,  2 => 90,  3 => 90,  4 => 65,  5 => 75,
     6 => 65,  7 => 55,  8 => 65,  9 => 75, 10 => 70,
    11 => 55, 12 => 75, 13 => 70, 14 => 90, 15 => 90,
    16 => 90, 17 => 90, 18 => 60, 19 => 75, 20 => 60,
    21 => 68, 22 => 65, 23 => 70, 24 => 55, 25 => 75,
    26 => 70, 27 => 90, 28 => 90, 29 => 90, 30 => 90,
    31 => 75, 32 => 65, 33 => 55, 34 => 68, 35 => 70,
    36 => 70, 37 => 55, 38 => 75, 39 => 70, 40 => 75,
    41 => 75, 42 => 55, 43 => 75, 44 => 75, 45 => 70,
    46 => 70, 47 => 55, 48 => 70, 49 => 70,
];

/**
 * Power-priority pitches: each has a dedicated socket instead of sharing a
 * panel. A vehicle drawing more than 4 A goes here first.
 */
const PITCHES_POWER = [1, 2, 3, 4, 9, 13, 14, 15, 16, 17, 18, 26, 27, 28, 29, 30, 31, 39, 44];

/** Reserved for vehicles of effective length 7.5 m or more. Mandatory. */
const PITCHES_PROTECTED = [1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30, 44];

/**
 * General pitches: used by any vehicle that physically fits them, with no
 * limit on how many levels up that is (rules R2, exceptions).
 */
const PITCHES_GENERAL = [4, 13, 26, 39];

/**
 * Physical columns as drawn on the map, listed from the street end (top) to
 * the far end (bottom). The position in the list is the "row": 0 touches the
 * street. The engine fills from the largest row first.
 */
function pitchColumns(): array
{
    return [
        'A' => [1, 2, 3, 4],
        'B' => [13, 12, 11, 10, 9, 8, 7, 6, 5],
        'C' => [14, 15, 16, 17],
        'D' => [26, 25, 24, 23, 22, 21, 20, 19, 18],
        'E' => [27, 28, 29, 30],
        'F' => [39, 38, 37, 36, 35, 34, 33, 32, 31],
        'G' => [44, 43, 42, 41, 40],
        'H' => [49, 48, 47, 46, 45],   // top row: the manager uses it for other things and keeps it closed with permanent freezes (map sidebar)
    ];
}

/**
 * Facing pitches across columns. A long pitch (about 2.2 short pitches tall)
 * sits beside the short pitches it faces. Overlaps smaller than half a short
 * pitch are ignored. Read from the map; confirmed by the manager.
 */
function pitchFacing(): array
{
    return [
         1 => [13, 12],
         2 => [11, 10, 9],
         3 => [9, 8, 7],
         4 => [6, 5],
        14 => [26, 25],
        15 => [24, 23, 22],
        16 => [22, 21, 20],
        17 => [19, 18],
        27 => [39, 38],
        28 => [37, 36, 35],
        29 => [35, 34, 33],
        30 => [32, 31],
    ];
}

/**
 * Facts per pitch, keyed by pitch number:
 *   length    int   tenths of a metre
 *   level     int   see LENGTH_LEVELS
 *   column    string  'A'..'H'
 *   row       int   0 = street side of its column
 *   power     bool  power-priority pitch
 *   protected bool  7.5 m and above only
 *   general   bool  no level limit
 *
 * Built once, then cached in a static variable: the data never changes
 * during a request, so rebuilding it on every call would be wasted work.
 */
function pitchInventory(): array
{
    static $inventory = null;
    if ($inventory !== null) {
        return $inventory;
    }

    $inventory = [];
    foreach (pitchColumns() as $column => $pitches) {
        foreach ($pitches as $row => $number) {
            $length = PITCH_LENGTHS[$number];
            $inventory[$number] = [
                'length'    => $length,
                'level'     => LENGTH_LEVELS[$length],
                'column'    => $column,
                'row'       => $row,
                'power'     => in_array($number, PITCHES_POWER, true),
                'protected' => in_array($number, PITCHES_PROTECTED, true),
                'general'   => in_array($number, PITCHES_GENERAL, true),
            ];
        }
    }
    ksort($inventory);   // pitch number order, not column order

    return $inventory;
}

/**
 * Pitches physically beside the given one: the previous and next pitch in
 * its column, plus the pitches facing it across columns (in both directions,
 * so the relation is symmetric).
 *
 * @return int[] Sorted pitch numbers; empty for an unknown pitch.
 */
function pitchNeighbours(int $pitch): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $link = static function (int $a, int $b) use (&$map): void {
            $map[$a][$b] = true;
            $map[$b][$a] = true;
        };

        foreach (pitchColumns() as $pitches) {
            for ($i = 1, $n = count($pitches); $i < $n; $i++) {
                $link($pitches[$i - 1], $pitches[$i]);
            }
        }
        foreach (pitchFacing() as $long => $facing) {
            foreach ($facing as $short) {
                $link($long, $short);
            }
        }
    }

    $neighbours = array_keys($map[$pitch] ?? []);
    sort($neighbours);

    return $neighbours;
}

/**
 * Length level of a vehicle: the level of the shortest pitch class that is
 * long enough for its effective length.
 *
 * @param int $effectiveTenths Result of effectiveLengthTenths().
 * @return int|null null when no pitch is long enough (longer than 9 m).
 */
function vehicleLevel(int $effectiveTenths): ?int
{
    // LENGTH_LEVELS keys are in ascending order, so the first class that
    // fits is the shortest one that fits.
    foreach (LENGTH_LEVELS as $classLength => $level) {
        if ($classLength >= $effectiveTenths) {
            return $level;
        }
    }

    return null;
}
