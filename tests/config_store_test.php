<?php
declare(strict_types=1);

// ============================================================
//  config_store_test.php — Command-line tests for config_store.php
//
//  Run from the repository root (no database needed):
//      php tests/config_store_test.php
//
//  Covers the two promises of the file:
//    • the engine's door (configSaveAuto) can only change "auto";
//    • bUI's door (configSaveManual) never loses the engine's blocks;
//  plus validation, fail-closed reading and the merged view for the form.
// ============================================================

require dirname(__DIR__) . '/app/includes/config_store.php';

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

function throwsStore(callable $fn): bool
{
    try {
        $fn();
    } catch (ConfigStoreException) {
        return true;
    }
    return false;
}

$rule = fn (string $len, string $from = '10/08/2030', string $to = '12/08/2030'): array =>
    ['startDate' => $from, 'endDate' => $to, 'length' => $len];

$manual = [
    'arrivalDisabledDates'    => ['24/12/2030'],
    'departureDisabledDates'  => [],
    'globalAvailability'      => ['start' => '09:15', 'end' => '19:30'],
    'arrivalTimeRestrictions' => [],
    'lengthRestrictions'      => [$rule('6.0', '01/08/2030', '03/08/2030')],
];
$auto = [
    'updatedAt'            => '2030-06-20 09:15:00',
    'arrivalDisabledDates' => ['10/08/2030', '24/12/2030'],
    'lengthRestrictions'   => [$rule('5.4') + ['startTime' => '19:31', 'endTime' => '23:59']],
];

// ── Validation ──
check('the real current file shape is valid', configValidateManual($manual), null);
check('bUI cannot send an "auto" key', configValidateManual($manual + ['auto' => $auto]), 'Chiave non consentita: auto');
check('8.0 m is an allowed length', configValidateManual(['lengthRestrictions' => [$rule('8.0')]]), null);
check('8.2 m is not (the form never offers it)', configValidateManual(['lengthRestrictions' => [$rule('8.2')]]) !== null, true);
check('8.4 m is not', configValidateManual(['lengthRestrictions' => [$rule('8.4')]]) !== null, true);
check('impossible date refused', configValidateManual(['arrivalDisabledDates' => ['31/02/2030']]) !== null, true);
check('half a time window refused', configValidateManual(['lengthRestrictions' => [$rule('5.0') + ['startTime' => '19:31']]]) !== null, true);
check('25:00 refused', configValidateManual(['globalAvailability' => ['start' => '09:00', 'end' => '25:00']]) !== null, true);
check('hand-made length rules are capped at 200', configValidateManual(['lengthRestrictions' => array_fill(0, 201, $rule('5.0'))]) !== null, true);
check('automatic length rules may go to 600', configValidateAuto(['lengthRestrictions' => array_fill(0, 600, $rule('5.0'))]), null);
check('valid auto section', configValidateAuto($auto), null);
check('auto cannot carry globalAvailability', configValidateAuto(['globalAvailability' => ['start' => '00:00', 'end' => '23:59']]) !== null, true);
check('auto cannot carry hand-made lengthRestrictions with bad lengths', configValidateAuto(['lengthRestrictions' => [$rule('9.9')]]) !== null, true);

// ── Files ──
$dir  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'config_store_test_' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . DIRECTORY_SEPARATOR . 'config2.json';

check('missing file reads as empty config', configRead($file), []);

// bUI saves first (no auto section yet)
configSaveManual($file, $manual);
check('first save by bUI writes the hand-made part', configRead($file), $manual);

// the engine writes its part
configSaveAuto($file, $auto);
$both = configRead($file);
check('engine save adds "auto"', $both['auto'], $auto);
check('engine save leaves every hand-made key untouched', array_diff_key($both, ['auto' => 1]), $manual);

// the engine runs again with nothing to block: its section is replaced, hand-made stays
configSaveAuto($file, ['updatedAt' => '2030-06-21 09:15:00', 'arrivalDisabledDates' => [], 'lengthRestrictions' => []]);
$cleared = configRead($file);
check('engine can remove its own blocks', $cleared['auto']['lengthRestrictions'], []);
check('engine cannot remove hand-made blocks', $cleared['lengthRestrictions'], $manual['lengthRestrictions']);

// bUI saves again: auto survives
configSaveAuto($file, $auto);
$edited = $manual;
$edited['arrivalDisabledDates'][] = '25/12/2030';
configSaveManual($file, $edited);
$after = configRead($file);
check('a save from bUI keeps the engine\'s blocks', $after['auto'], $auto);
check('a save from bUI applies the manager\'s change', $after['arrivalDisabledDates'], ['24/12/2030', '25/12/2030']);

// invalid auto is refused and the file is unchanged
$before = file_get_contents($file);
check('invalid auto section throws', throwsStore(fn () => configSaveAuto($file, ['lengthRestrictions' => [$rule('9.9')]])), true);
check('invalid auto section changes nothing', file_get_contents($file), $before);

// fail closed on a broken file
file_put_contents($file, '{ oops');
check('broken file: read throws', throwsStore(fn () => configRead($file)), true);
check('broken file: engine write throws', throwsStore(fn () => configSaveAuto($file, $auto)), true);
check('broken file: bUI write throws', throwsStore(fn () => configSaveManual($file, $manual)), true);
check('broken file is left exactly as it was', file_get_contents($file), '{ oops');

// no litter
check('no temporary file left behind', file_exists($file . '.tmp'), false);

// an empty arrivalTimeRestrictions stays an object ({}), not a list ([])
file_put_contents($file, '{"arrivalTimeRestrictions": {}, "lengthRestrictions": []}');
configSaveAuto($file, $auto);
check('empty arrivalTimeRestrictions is still written as {}', str_contains((string) file_get_contents($file), '"arrivalTimeRestrictions": {}'), true);

// missing folder
check('missing folder throws', throwsStore(fn () => configSaveAuto($dir . '/nope/config2.json', $auto)), true);

// ── The merged view the form reads ──
$merged = configMerged(['auto' => $auto] + $manual);
check('merged: "auto" is not exposed', array_key_exists('auto', $merged), false);
check('merged: dates are joined and de-duplicated, hand-made first',
    $merged['arrivalDisabledDates'], ['24/12/2030', '10/08/2030']);
check('merged: length rules are hand-made first, then automatic',
    array_column($merged['lengthRestrictions'], 'length'), ['6.0', '5.4']);
check('merged: globalAvailability is the hand-made one', $merged['globalAvailability'], $manual['globalAvailability']);
check('merged: an old file without "auto" comes out unchanged in content',
    configMerged($manual)['lengthRestrictions'], $manual['lengthRestrictions']);
check('merged: keys are re-indexed (a JSON array, not an object)', array_is_list($merged['arrivalDisabledDates']), true);

// ── Arrival hours chosen by the engine (auto.arrivalTimeRestrictions) ──
$hours = ['31/10/2030' => [['start' => '16:15', 'end' => '19:15']]];
check('auto may carry arrivalTimeRestrictions', configValidateAuto($auto + ['arrivalTimeRestrictions' => $hours]), null);
check('auto arrivalTimeRestrictions: bad time refused', configValidateAuto(['arrivalTimeRestrictions' => ['31/10/2030' => [['start' => '25:00', 'end' => '19:15']]]]) !== null, true);
check('auto arrivalTimeRestrictions: bad date refused', configValidateAuto(['arrivalTimeRestrictions' => ['31/02/2030' => [['start' => '16:15', 'end' => '19:15']]]]) !== null, true);
check('auto arrivalTimeRestrictions: incomplete range refused', configValidateAuto(['arrivalTimeRestrictions' => ['31/10/2030' => [['start' => '16:15']]]]) !== null, true);
check('hand-made validation still refuses the same bad time', configValidateManual(['arrivalTimeRestrictions' => ['31/10/2030' => [['start' => '25:00', 'end' => '19:15']]]]) !== null, true);

configSaveAuto($file, $auto + ['arrivalTimeRestrictions' => $hours]);
check('the engine saves its hours into auto only', configRead($file)['auto']['arrivalTimeRestrictions'], $hours);
check('and leaves the hand-made arrivalTimeRestrictions alone (still empty)', configRead($file)['arrivalTimeRestrictions'], []);
configSaveAuto($file, ['arrivalTimeRestrictions' => []]);
check('an empty auto.arrivalTimeRestrictions is written as {}', str_contains((string) file_get_contents($file), '"arrivalTimeRestrictions": {}'), true);

// merged view: the engine's hours reach the form
$m = configMerged(['auto' => $auto + ['arrivalTimeRestrictions' => $hours]] + $manual);
check('merged: the engine\'s hours are in the flat arrivalTimeRestrictions', $m['arrivalTimeRestrictions'], $hours);
// the manager has ranges for the same day: an arrival must satisfy both
$byHand = ['31/10/2030' => [['start' => '09:15', 'end' => '12:00'], ['start' => '15:00', 'end' => '18:00']], '01/11/2030' => [['start' => '10:00', 'end' => '12:00']]];
$m = configMerged(['auto' => ['arrivalTimeRestrictions' => $hours], 'arrivalTimeRestrictions' => $byHand] + $manual);
check('merged: same date, hand-made and engine ranges are intersected', $m['arrivalTimeRestrictions']['31/10/2030'], [['start' => '16:15', 'end' => '18:00']]);
check('merged: a date only the manager restricts is kept as it is', $m['arrivalTimeRestrictions']['01/11/2030'], [['start' => '10:00', 'end' => '12:00']]);
// disjoint: the form reads an empty list as "no restriction", so the date is disabled instead
$m = configMerged(['auto' => ['arrivalTimeRestrictions' => $hours], 'arrivalTimeRestrictions' => ['31/10/2030' => [['start' => '09:15', 'end' => '12:00']]]] + $manual);
check('merged: disjoint ranges disable the date', in_array('31/10/2030', $m['arrivalDisabledDates'], true), true);
check('merged: and leave no empty list behind', isset($m['arrivalTimeRestrictions']['31/10/2030']), false);
// an empty list by hand means "no restriction by hand"
$m = configMerged(['auto' => ['arrivalTimeRestrictions' => $hours], 'arrivalTimeRestrictions' => ['31/10/2030' => []]] + $manual);
check('merged: an empty hand-made list does not hide the engine\'s range', $m['arrivalTimeRestrictions']['31/10/2030'], [['start' => '16:15', 'end' => '19:15']]);
check('merged: no engine hours -> the hand-made key is exactly what the file had', configMerged($manual)['arrivalTimeRestrictions'], $manual['arrivalTimeRestrictions']);
check('intersect: touching ranges share their single instant', configIntersectRanges([['start' => '09:00', 'end' => '12:00']], [['start' => '12:00', 'end' => '14:00']]), [['start' => '12:00', 'end' => '12:00']]);
check('intersect: disjoint ranges give nothing', configIntersectRanges([['start' => '09:00', 'end' => '11:00']], [['start' => '12:00', 'end' => '14:00']]), []);

// ── Deleting automatic blocks (autoDismissed) ──
$none = ['dates' => [], 'hours' => [], 'lengths' => []];
check('autoDismissed is a manual key and validates', configValidateManual(['autoDismissed' => $none]), null);
check('autoDismissed: unknown key refused', configValidateManual(['autoDismissed' => ['rooms' => []]]) !== null, true);
check('autoDismissed: bad date refused', configValidateManual(['autoDismissed' => ['dates' => ['31/02/2030']] + $none]) !== null, true);
check('autoDismissed: lengths may carry a time window (a timed automatic rule that was deleted)', configValidateManual(['autoDismissed' => ['lengths' => [$rule('5.4') + ['startTime' => '10:00', 'endTime' => '12:00']]] + $none]), null);
check('autoDismissed: a time window needs both times', configValidateManual(['autoDismissed' => ['lengths' => [$rule('5.4') + ['startTime' => '10:00']]] + $none]) !== null, true);
check('the engine\'s door still refuses autoDismissed (it is the manager\'s)', configValidateAuto(['autoDismissed' => $none]) !== null, true);

// A timed dismissal cuts only timed rules; a whole-day rule on the same dates and length is left alone.
$timedGone = [$rule('5.4') + ['startTime' => '08:30', 'endTime' => '12:00']];
check('timed dismissal: removes the timed rule of that length and date',
    configSubtractDismissedLengths($rule('5.4') + ['startTime' => '08:30', 'endTime' => '11:30'], $timedGone), []);
check('timed dismissal: leaves a whole-day rule of the same length and date',
    count(configSubtractDismissedLengths($rule('5.4'), $timedGone)), 1);

// Subtracting nights from a run: 10-12 Aug minus 11 Aug leaves two pieces; other lengths are untouched.
check('subtract the middle night: two pieces', array_map(fn (array $r): string => $r['startDate'] . '-' . $r['endDate'], configSubtractDismissedLengths($rule('5.4'), [$rule('5.4', '11/08/2030', '11/08/2030')])),
    ['10/08/2030-10/08/2030', '12/08/2030-12/08/2030']);
check('subtract all of it: nothing left', configSubtractDismissedLengths($rule('5.4'), [$rule('5.4', '09/08/2030', '13/08/2030')]), []);
check('another length: untouched', count(configSubtractDismissedLengths($rule('5.4'), [$rule('5.6', '10/08/2030', '12/08/2030')])), 1);
check('subtract the first night: the rest starts the day after', configSubtractDismissedLengths($rule('5.4'), [$rule('5.4', '10/08/2030', '10/08/2030')])[0]['startDate'], '11/08/2030');
check('other fields of the rule survive the cut', configSubtractDismissedLengths($rule('5.4') + ['startTime' => '19:31', 'endTime' => '23:59'], [$rule('5.4', '10/08/2030', '10/08/2030')])[0]['endTime'], '23:59');

$autoFull = ['updatedAt' => 'x', 'arrivalDisabledDates' => ['30/10/2030', '01/11/2030'],
             'arrivalTimeRestrictions' => ['31/10/2030' => [['start' => '16:15', 'end' => '19:15']], '02/11/2030' => [['start' => '10:00', 'end' => '19:15']]],
             'lengthRestrictions' => [$rule('5.4', '10/08/2030', '12/08/2030'), $rule('5.6', '10/08/2030', '12/08/2030')]];
$applied = configApplyDismissed($autoFull, ['dates' => ['30/10/2030'], 'hours' => ['31/10/2030'], 'lengths' => [$rule('5.4', '11/08/2030', '11/08/2030')]]);
check('apply: the deleted date goes, the other stays', $applied['arrivalDisabledDates'], ['01/11/2030']);
check('apply: the deleted day\'s hours go, the other day stays', array_keys($applied['arrivalTimeRestrictions']), ['02/11/2030']);
check('apply: the run is split around the deleted night, 5.6 untouched', count($applied['lengthRestrictions']), 3);
check('apply: when every hour range is deleted the key disappears', array_key_exists('arrivalTimeRestrictions', configApplyDismissed($autoFull, ['hours' => ['31/10/2030', '02/11/2030']])), false);
check('prune: past dismissals are forgotten, future ones kept',
    configPruneDismissed(['dates' => ['01/01/2020', '01/01/2099'], 'hours' => ['01/01/2020'], 'lengths' => [$rule('5.4', '01/01/2020', '02/01/2020'), $rule('5.4', '01/01/2099', '02/01/2099')]], '2030-01-01'),
    ['dates' => ['01/01/2099'], 'hours' => [], 'lengths' => [$rule('5.4', '01/01/2099', '02/01/2099')]]);

// The whole path: bUI saves a deletion, "auto" loses that block at once, the manager's other blocks are intact.
configSaveManual($file, $manual);
configSaveAuto($file, $autoFull + []);
$edited = $manual + ['autoDismissed' => ['dates' => ['30/10/2099'], 'hours' => ['31/10/2099'], 'lengths' => []]];
configSaveAuto($file, ['updatedAt' => 'x', 'arrivalDisabledDates' => ['30/10/2099', '01/11/2099'], 'arrivalTimeRestrictions' => ['31/10/2099' => [['start' => '16:15', 'end' => '19:15']]], 'lengthRestrictions' => []]);
configSaveManual($file, $edited);
$saved = configRead($file);
check('save from bUI with a deletion: the date leaves "auto" immediately', $saved['auto']['arrivalDisabledDates'], ['01/11/2099']);
check('save from bUI with a deletion: the hours leave "auto" immediately', array_key_exists('arrivalTimeRestrictions', $saved['auto']), false);
check('the deletion is remembered for the engine', $saved['autoDismissed']['dates'], ['30/10/2099']);
check('the manager\'s own blocks came through unchanged', array_intersect_key($saved, $manual), $manual);
check('merged: the form never sees autoDismissed or auto', array_key_exists('autoDismissed', configMerged($saved)) || array_key_exists('auto', configMerged($saved)), false);

// ── The one thing the engine may delete: the manager's arrival range on a date where it writes the stricter one ──
$fl = ['31/10/2099' => [['start' => '14:15', 'end' => '19:15']]];
$autoMove = ['updatedAt' => 'x', 'arrivalDisabledDates' => [], 'lengthRestrictions' => [],
             'arrivalTimeRestrictions' => ['31/10/2099' => [['start' => '16:00', 'end' => '19:15']]], 'arrivalFloors' => $fl];
$managerFile = array_replace($manual, ['arrivalTimeRestrictions' => ['31/10/2099' => [['start' => '14:15', 'end' => '19:15']], '01/11/2099' => [['start' => '10:00', 'end' => '12:00']]]]);
configSaveManual($file, $managerFile);
check('auto may carry arrivalFloors', configValidateAuto($autoMove), null);
check('arrivalFloors: bad time refused', configValidateAuto(['arrivalFloors' => ['31/10/2099' => [['start' => '99:00', 'end' => '19:15']]]]) !== null, true);
check('bUI cannot write arrivalFloors (the engine\'s key)', configValidateManual(['arrivalFloors' => $fl]) !== null, true);
$before = file_get_contents($file);
check('takeover without the record in auto is refused', throwsStore(fn () => configSaveAuto($file, array_diff_key($autoMove, ['arrivalFloors' => 1]), ['31/10/2099'])), true);
check('takeover of a date that has no stricter range in auto is refused', throwsStore(fn () => configSaveAuto($file, $autoMove, ['01/11/2099'])), true);
check('a refused takeover changes nothing', file_get_contents($file), $before);
configSaveAuto($file, $autoMove, ['31/10/2099']);
$moved = configRead($file);
check('takeover: the manager\'s range for that ONE date is gone', array_keys($moved['arrivalTimeRestrictions']), ['01/11/2099']);
check('takeover: the manager\'s range for the other date is intact', $moved['arrivalTimeRestrictions']['01/11/2099'], [['start' => '10:00', 'end' => '12:00']]);
check('takeover: every other key of the manager\'s is intact', array_diff_key($moved, ['auto' => 1, 'arrivalTimeRestrictions' => 1]), array_diff_key($managerFile, ['arrivalTimeRestrictions' => 1]));
check('takeover: the stricter range and the record are in auto', [$moved['auto']['arrivalTimeRestrictions'], $moved['auto']['arrivalFloors']], [$autoMove['arrivalTimeRestrictions'], $fl]);
configSaveAuto($file, $autoMove);
check('a normal engine save (no takeover) leaves the manager\'s ranges alone', array_keys(configRead($file)['arrivalTimeRestrictions']), ['01/11/2099']);
check('dismissing the hours also forgets the record of the original',
    array_key_exists('arrivalFloors', configApplyDismissed($autoMove, ['hours' => ['31/10/2099']])), false);
check('merged: the form never sees arrivalFloors', array_key_exists('arrivalFloors', configMerged(configRead($file))), false);

// ── Free pitches per pool (auto.lengthPools) ──
$pools = fn (array $over = []): array => array_replace([
    'reserve' => 1,
    'buckets' => [['lengths' => ['7.0'], 'own' => [0], 'overflow' => [1]], ['lengths' => ['7.2', '7.4'], 'own' => [1], 'overflow' => []]],
    'nights'  => [['startDate' => '10/08/2030', 'endDate' => '11/08/2030', 'free' => [0, 2]]],
], $over);
check('lengthPools: a valid section passes', configValidateAuto($auto + ['lengthPools' => $pools()]), null);
check('lengthPools: a bucket may carry its own reserve', configValidateAuto(['lengthPools' => $pools(['buckets' => [['lengths' => ['7.2', '7.4'], 'own' => [1], 'overflow' => [0], 'reserve' => 2]]])]), null);
check('lengthPools: a bucket reserve as text is refused', configValidateAuto(['lengthPools' => $pools(['buckets' => [['lengths' => ['7.2'], 'own' => [1], 'overflow' => [0], 'reserve' => '2']]])]) !== null, true);
check('lengthPools: 250 runs are the limit', configValidateAuto(['lengthPools' => $pools(['nights' => array_fill(0, 250, $pools()['nights'][0])])]), null);
check('lengthPools: 251 runs are refused', configValidateAuto(['lengthPools' => $pools(['nights' => array_fill(0, 251, $pools()['nights'][0])])]) !== null, true);
check('lengthPools: a pool index beyond the counts is refused', configValidateAuto(['lengthPools' => $pools(['buckets' => [['lengths' => ['7.0'], 'own' => [5], 'overflow' => []]]])]) !== null, true);
check('lengthPools: a length the form never offers is refused', configValidateAuto(['lengthPools' => $pools(['buckets' => [['lengths' => ['9.9'], 'own' => [0], 'overflow' => []]]])]) !== null, true);
check('lengthPools: a negative count is refused', configValidateAuto(['lengthPools' => $pools(['nights' => [['startDate' => '10/08/2030', 'endDate' => '10/08/2030', 'free' => [-1, 2]]]])]) !== null, true);
check('lengthPools: counts as text are refused', configValidateAuto(['lengthPools' => $pools(['nights' => [['startDate' => '10/08/2030', 'endDate' => '10/08/2030', 'free' => ['0', '2']]]])]) !== null, true);
check('lengthPools: nights with a different number of pools are refused', configValidateAuto(['lengthPools' => $pools(['nights' => [
    ['startDate' => '10/08/2030', 'endDate' => '10/08/2030', 'free' => [0, 2]], ['startDate' => '12/08/2030', 'endDate' => '12/08/2030', 'free' => [0, 2, 1]]]])]) !== null, true);
check('lengthPools: a bad date is refused', configValidateAuto(['lengthPools' => $pools(['nights' => [['startDate' => '31/02/2030', 'endDate' => '01/03/2030', 'free' => [0, 2]]]])]) !== null, true);
check('lengthPools: an extra key is refused', configValidateAuto(['lengthPools' => $pools() + ['note' => 'x']]) !== null, true);
check('lengthPools: bUI cannot send it (hand-made keys do not include it)', configValidateManual($manual + ['lengthPools' => $pools()]) !== null, true);

$poolFile = $dir . DIRECTORY_SEPARATOR . 'pools.json';
configSaveManual($poolFile, $manual);
configSaveAuto($poolFile, $auto + ['lengthPools' => $pools()]);
check('lengthPools: saved in "auto"', configRead($poolFile)['auto']['lengthPools'], $pools());
check('lengthPools: the hand-made part is untouched by that save', configRead($poolFile)['lengthRestrictions'], $manual['lengthRestrictions']);
check('lengthPools: the form receives it as a top-level key', configMerged(configRead($poolFile))['lengthPools'], $pools());
configSaveAuto($poolFile, $auto);
check('lengthPools: the next run replaces "auto" as a whole, so the section is gone', array_key_exists('lengthPools', configRead($poolFile)['auto']), false);
check('lengthPools: and the form no longer sees the key', array_key_exists('lengthPools', configMerged(configRead($poolFile))), false);
configSaveAuto($poolFile, $auto + ['lengthPools' => $pools()]);
configSaveManual($poolFile, $manual);
check('lengthPools: a save from bUI.php keeps the engine\'s section', configRead($poolFile)['auto']['lengthPools'], $pools());

// ── Path rules ──
putenv('GESTIONALE_CONFIG_JSON=/x/config2.json');
check('path: explicit override wins', configStorePath(), '/x/config2.json');
putenv('GESTIONALE_CONFIG_JSON');
putenv('GESTIONALE_ROOT=/dev/root');
check('path: dev root', configStorePath(), '/dev/root' . DIRECTORY_SEPARATOR . 'reservations' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config2.json');
putenv('GESTIONALE_ROOT');
check('path: production fallback unchanged', configStorePath(), 'C:\\path\\to\\reservations\\app\\config2.json');

// ── Departure limits (auto.departureLimits): until what time a stay of a length may leave on a date ──
$limit = ['date' => '06/12/2026', 'length' => '7.4', 'latest' => '15:30'];
check('departureLimits: a valid list passes', configValidateAuto($auto + ['departureLimits' => [$limit, ['date' => '06/12/2026', 'length' => '7.2', 'latest' => '15:30']]]), null);
check('departureLimits: an empty list passes', configValidateAuto($auto + ['departureLimits' => []]), null);
check('departureLimits: bad time is refused', configValidateAuto($auto + ['departureLimits' => [['latest' => '25:00'] + $limit]]) !== null, true);
check('departureLimits: bad date is refused', configValidateAuto($auto + ['departureLimits' => [['date' => '31/02/2026'] + $limit]]) !== null, true);
check('departureLimits: a length the form never offers is refused', configValidateAuto($auto + ['departureLimits' => [['length' => '9.9'] + $limit]]) !== null, true);
check('departureLimits: a missing field is refused', configValidateAuto($auto + ['departureLimits' => [['date' => '06/12/2026', 'length' => '7.4']]]) !== null, true);
check('departureLimits: an extra field is refused', configValidateAuto($auto + ['departureLimits' => [$limit + ['note' => 'x']]]) !== null, true);
check('departureLimits: an object instead of a list is refused', configValidateAuto($auto + ['departureLimits' => ['a' => $limit]]) !== null, true);
check('departureLimits: ' . CONFIG_MAX_DEPARTURE_LIMITS . ' entries are the limit', configValidateAuto($auto + ['departureLimits' => array_fill(0, CONFIG_MAX_DEPARTURE_LIMITS, $limit)]), null);
check('departureLimits: one more is refused', configValidateAuto($auto + ['departureLimits' => array_fill(0, CONFIG_MAX_DEPARTURE_LIMITS + 1, $limit)]) !== null, true);
check('departureLimits: bUI cannot send it (hand-made keys do not include it)', configValidateManual($manual + ['departureLimits' => [$limit]]) !== null, true);

$limitFile = $dir . DIRECTORY_SEPARATOR . 'limits.json';
configSaveManual($limitFile, $manual);
configSaveAuto($limitFile, $auto + ['departureLimits' => [$limit]]);
check('departureLimits: saved in "auto"', configRead($limitFile)['auto']['departureLimits'], [$limit]);
check('departureLimits: the hand-made part is untouched by that save', configRead($limitFile)['lengthRestrictions'], $manual['lengthRestrictions']);
check('departureLimits: the form receives them as a top-level key', configMerged(configRead($limitFile))['departureLimits'], [$limit]);
configSaveManual($limitFile, array_diff_key(configRead($limitFile), ['auto' => 1]));   // bUI sends only the hand-made part; the engine's part must survive it
check('departureLimits: a save from bUI keeps them', configRead($limitFile)['auto']['departureLimits'], [$limit]);
configSaveAuto($limitFile, $auto);
check('departureLimits: the next run replaces "auto" as a whole, so they are gone', array_key_exists('departureLimits', configRead($limitFile)['auto']), false);
check('departureLimits: the merged view has no key when there are none', array_key_exists('departureLimits', configMerged(configRead($limitFile))), false);

// cleanup
foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($dir);

echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "{$failures} test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
