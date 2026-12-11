<?php
declare(strict_types=1);

// ============================================================
//  try_vehicle.php — Ask the rules about ONE vehicle
//
//  Usage (from the repository root):
//      php tests/try_vehicle.php <declared length m> [Corrente A] [pitch]
//
//  Examples:
//      php tests/try_vehicle.php 6.2 10       a 6.2 m vehicle drawing 10 A
//      php tests/try_vehicle.php 5.4          a 5.4 m vehicle, no power
//      php tests/try_vehicle.php 7.0 10 44    why is pitch 44 yes or no?
//
//  Not a test (it asserts nothing): a tool to read the rules'
//  answer and compare it with your own judgement. No database.
// ============================================================

require dirname(__DIR__) . '/app/includes/pitch_rules.php';
require dirname(__DIR__) . '/app/includes/pitch_eligibility.php';

if ($argc < 2 || !is_numeric($argv[1])) {
    fwrite(STDERR, "Usage: php tests/try_vehicle.php <declared length m> [Corrente A] [pitch]\n");
    exit(2);
}

$declared  = (float) $argv[1];
$corrente  = $argv[2] ?? null;
$onePitch  = isset($argv[3]) ? (int) $argv[3] : null;

// Step 1: R1. Declared length -> effective length (tenths of a metre).
$effective = effectiveLengthTenths($declared);
if ($effective === null) {
    echo "Declared length {$declared} m is not usable: no assignment.\n";
    exit(0);
}

// Step 2: power vehicle? Corrente above 4 A.
$isPower = isPowerVehicle($corrente);

// Step 3: the vehicle's own length level (see LENGTH_LEVELS).
$level = vehicleLevel($effective);

printf("Declared length : %.1f m\n", $declared);
printf("Effective length: %.1f m\n", $effective / 10);
printf("Corrente        : %s -> %s\n", $corrente ?? '(none)', $isPower ? 'power vehicle' : 'not a power vehicle');
printf("Own level       : %s\n\n", $level === null ? 'none (longer than 9 m)' : (string) $level);

// Mode 1: explain a single pitch.
if ($onePitch !== null) {
    $r = pitchEligibilityReason($effective, $isPower, $onePitch);
    printf("Pitch %d: %s (%s)\n", $onePitch, $r['eligible'] ? 'ELIGIBLE' : 'not eligible', $r['reason']);
    exit(0);
}

// Mode 2: list every eligible pitch, grouped by pitch length.
$inventory = pitchInventory();
$groups = [];
foreach (eligiblePitches($effective, $isPower) as $pitch) {
    $groups[$inventory[$pitch]['length']][] = $pitch . ($inventory[$pitch]['power'] ? '*' : '');
}
ksort($groups);

echo "Eligible pitches (* = power-priority pitch):\n";
foreach ($groups as $length => $pitches) {
    printf("  %.1f m pitches: %s\n", $length / 10, implode(', ', $pitches));
}
if ($groups === []) {
    echo "  none\n";
}
