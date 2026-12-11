<?php
declare(strict_types=1);

// ============================================================
//  config_store.php — config2.json: hand-made blocks vs automatic blocks
//  Location : app/includes/config_store.php
//
//  The file and who may write what
//    config2.json holds every block the public booking form applies. It has
//    TWO owners, and each owner may write only its own part:
//
//      top-level keys (arrivalDisabledDates, departureDisabledDates,
//      globalAvailability, arrivalTimeRestrictions, lengthRestrictions)
//          = HAND-MADE blocks. Written only by bUI.php (configSaveManual).
//      "auto" object
//          = AUTOMATIC blocks. Written only by the pitch engine
//            (configSaveAuto). The engine replaces this object as a whole on
//            every run, so a block disappears by itself when the pitches are
//            free again. It can never remove a hand-made block, because it
//            never writes the top-level keys.
//
//        {
//          "arrivalDisabledDates": ["24/12/2030"],        <- by hand
//          "lengthRestrictions":   [ ... ],               <- by hand
//          "globalAvailability":   {"start":"09:15","end":"19:30"},
//          "auto": {
//            "updatedAt": "2030-06-20 09:15:00",
//            "arrivalDisabledDates": ["10/08/2030"],      <- by the engine
//            "arrivalTimeRestrictions": {"31/10/2030": [{"start":"16:15","end":"19:15"}]},
//            "arrivalFloors": {"31/10/2030": [{"start":"14:15","end":"19:15"}]},   <- the manager's range the engine moved
//            "lengthRestrictions": [ {"startDate":"10/08/2030",
//                  "endDate":"12/08/2030","length":"5.4",
//                  "startTime":"19:31","endTime":"23:59"} ],
//            "lengthPools": {"reserve":1, "buckets":[{"lengths":["7.0"],"own":[5],"overflow":[6],"reserve":1}, ...],
//                  "nights":[{"startDate":"10/08/2030","endDate":"11/08/2030","free":[2,0,1,...]}]}
//                                                           <- free pitches per pool (group bookings, see pitch_availability.php)
//          }
//        }
//
//  Why the by-hand keys keep their old position: the old config2.php and the
//  old form read only those keys, so a file written by this code still works
//  with them while the new config2.php is being deployed.
//
//  Reading: configMerged() turns the file into the flat shape the form
//  expects, hand-made entries first, then automatic ones. The reservations
//  project has its own copy of that merge in config2.php (separate project,
//  separate deployment): keep the two in sync.
//
//  Safe writing (both writers go through configMutate):
//    • one lock file next to the JSON, so bUI.php and the engine never write
//      at the same moment and lose each other's change;
//    • the new content goes to a temporary file that is rename()d over the
//      real one, so a reader sees the old file or the new one, never half;
//    • a file that exists but cannot be parsed stops the write (we never
//      overwrite what we cannot read).
//
//  Provides:
//    • configStorePath()      — where the file lives
//    • configValidateManual() — check a payload from bUI.php
//    • configValidateAuto()   — check the engine's "auto" object
//    • configRead()           — read the whole file
//    • configMutate()         — locked read-modify-write
//    • configSaveManual()     — replace the hand-made part, keep "auto"
//    • configSaveAuto()       — replace "auto", keep the hand-made part (one exception: see the function)
//    • configIntersectRanges() — arrival times allowed by both of two range lists
//    • configPruneDismissed() / configApplyDismissed() — the manager's deletions of automatic blocks
//    • configMerged()         — flat view for the public form
// ============================================================

/** Vehicle lengths the public form offers (5.0 to 8.0 m, step 0.2), as strings. */
const CONFIG_ALLOWED_LENGTHS = [
    '5.0', '5.2', '5.4', '5.6', '5.8',
    '6.0', '6.2', '6.4', '6.6', '6.8',
    '7.0', '7.2', '7.4', '7.6', '7.8',
    '8.0',
];

const CONFIG_MAX_BYTES        = 262144;   // 256 KB for the whole file
const CONFIG_MAX_DATES        = 365;
const CONFIG_MAX_MANUAL_RULES = 200;      // hand-made length rules
const CONFIG_MAX_AUTO_RULES   = 600;      // automatic length rules (one per length option)
const CONFIG_MAX_DEPARTURE_LIMITS = 600;  // automatic departure limits (one per length option and per date)
const CONFIG_MAX_POOL_RUNS    = 250;      // lengthPools: runs of nights with identical free counts (each carries one number per pool)
const CONFIG_MAX_POOLS        = 40;       // lengthPools: pools of pitches (the campsite has about a dozen)

/** Keys bUI.php may send; "auto" is deliberately absent. */
const CONFIG_MANUAL_KEYS = ['arrivalDisabledDates', 'departureDisabledDates',
                            'globalAvailability', 'arrivalTimeRestrictions', 'lengthRestrictions', 'autoDismissed'];

/** Raised when the file exists but cannot be trusted, or cannot be written. */
final class ConfigStoreException extends RuntimeException
{
}

/**
 * Where config2.json lives. Same override rules as the rest of the dev setup:
 *   1. GESTIONALE_CONFIG_JSON (set by dev/run.sh);
 *   2. GESTIONALE_ROOT set in the environment (dev root, used by the engine on
 *      the command line): <root>/reservations/app/config2.json;
 *   3. production: the Windows path, unchanged.
 * In production neither variable is set, so the third rule applies.
 */
function configStorePath(): string
{
    $override = getenv('GESTIONALE_CONFIG_JSON');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $root = getenv('GESTIONALE_ROOT');
    if (is_string($root) && $root !== '') {
        return $root . DIRECTORY_SEPARATOR . 'reservations' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config2.json';
    }

    return 'C:\\path\\to\\reservations\\app\\config2.json';
}

// ── Validation ────────────────────────────────────────────

/** DD/MM/YYYY — a real calendar date. */
function configIsValidDMY(mixed $v): bool
{
    if (!is_string($v) || preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $m) !== 1) {
        return false;
    }

    return checkdate((int) $m[2], (int) $m[1], (int) $m[3]);
}

/** HH:MM — 00:00 to 23:59. */
function configIsValidTime(mixed $v): bool
{
    return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1;
}

/**
 * Check a list of length rules (hand-made or automatic: same shape).
 * Returns an error sentence, or null when all is well.
 */
function configValidateLengthRules(mixed $rules, int $max): ?string
{
    if (!is_array($rules)) return 'lengthRestrictions deve essere un array.';
    if (count($rules) > $max) return "Troppe restrizioni lunghezza (max {$max}).";

    foreach ($rules as $r) {
        if (!is_array($r)) return 'Ogni restrizione lunghezza deve essere un oggetto.';
        if (!isset($r['startDate'], $r['endDate'], $r['length'])) return 'Restrizione lunghezza incompleta.';
        if (!configIsValidDMY($r['startDate'])) return 'Data inizio lunghezza non valida: ' . json_encode($r['startDate']);
        if (!configIsValidDMY($r['endDate']))   return 'Data fine lunghezza non valida: ' . json_encode($r['endDate']);
        if (!in_array($r['length'], CONFIG_ALLOWED_LENGTHS, true)) return 'Lunghezza non consentita: ' . json_encode($r['length']);

        // Optional time window: both present or both absent.
        $hasStart = isset($r['startTime']) && $r['startTime'] !== '';
        $hasEnd   = isset($r['endTime'])   && $r['endTime']   !== '';
        if ($hasStart !== $hasEnd) return 'startTime e endTime devono essere entrambi presenti o assenti.';
        if ($hasStart && !configIsValidTime($r['startTime'])) return 'Orario inizio lunghezza non valido: ' . json_encode($r['startTime']);
        if ($hasEnd   && !configIsValidTime($r['endTime']))   return 'Orario fine lunghezza non valido: ' . json_encode($r['endTime']);
    }

    return null;
}

/**
 * Check auto.lengthPools: {reserve, buckets: [{lengths, own, overflow, reserve?}], nights: [{startDate, endDate, free}]}.
 * A bucket's own "reserve" overrides the default one.
 * Pools are numbered 0..n-1; "own" and "overflow" list pool numbers, "free" has one count per pool.
 * Returns an error sentence, or null when all is well.
 */
function configValidatePools(mixed $p, int $maxRuns): ?string
{
    if (!is_array($p) || array_diff(array_keys($p), ['reserve', 'buckets', 'nights']) !== []) return 'lengthPools non valido.';
    if (!isset($p['reserve'], $p['buckets'], $p['nights'])) return 'lengthPools incompleto.';
    if (!is_int($p['reserve']) || $p['reserve'] < 0 || $p['reserve'] > 9) return 'Riserva non valida.';
    if (!is_array($p['buckets']) || $p['buckets'] === [] || count($p['buckets']) > count(CONFIG_ALLOWED_LENGTHS)) return 'Gruppi di lunghezza non validi.';
    if (!is_array($p['nights']) || count($p['nights']) > $maxRuns) return "Troppe voci in lengthPools (max {$maxRuns}).";

    $poolIds = static fn (mixed $ids, int $count): bool => is_array($ids) && array_is_list($ids)
        && array_filter($ids, static fn ($i): bool => !is_int($i) || $i < 0 || $i >= $count) === [];

    $count = null;   // number of pools, taken from the first night; every night must agree
    foreach ($p['nights'] as $n) {
        if (!is_array($n) || array_diff(array_keys($n), ['startDate', 'endDate', 'free']) !== [] || !isset($n['startDate'], $n['endDate'], $n['free'])) return 'Voce di lengthPools incompleta.';
        if (!configIsValidDMY($n['startDate']) || !configIsValidDMY($n['endDate'])) return 'Data non valida in lengthPools.';
        if (!is_array($n['free']) || !array_is_list($n['free']) || $n['free'] === [] || count($n['free']) > CONFIG_MAX_POOLS) return 'Conteggi di lengthPools non validi.';
        foreach ($n['free'] as $f) {
            if (!is_int($f) || $f < 0 || $f > 99) return 'Conteggio di piazzole non valido.';
        }
        $count ??= count($n['free']);
        if (count($n['free']) !== $count) return 'Numero di gruppi diverso tra le notti di lengthPools.';
    }
    foreach ($p['buckets'] as $b) {
        if (!is_array($b) || array_diff(array_keys($b), ['lengths', 'own', 'overflow', 'reserve']) !== [] || !isset($b['lengths'], $b['own'], $b['overflow'])) return 'Gruppo di lunghezza incompleto.';
        if (isset($b['reserve']) && (!is_int($b['reserve']) || $b['reserve'] < 0 || $b['reserve'] > 9)) return 'Riserva del gruppo non valida.';
        if (!is_array($b['lengths']) || $b['lengths'] === []) return 'Elenco lunghezze non valido.';
        foreach ($b['lengths'] as $length) {
            if (!in_array($length, CONFIG_ALLOWED_LENGTHS, true)) return 'Lunghezza non consentita: ' . json_encode($length);
        }
        $limit = $count ?? CONFIG_MAX_POOLS;
        if (!$poolIds($b['own'], $limit) || !$poolIds($b['overflow'], $limit)) return 'Indice di gruppo di piazzole non valido.';
    }

    return null;
}

/**
 * Check auto.departureLimits: a list of {date, length, latest}. "A stay of this length that LEAVES on this date after this
 * time is refused." `length` must be one of the form's lengths (matched exactly, like a length rule), `latest` an HH:MM time.
 * Returns an error sentence, or null when all is well.
 */
function configValidateDepartureLimits(mixed $limits, int $max): ?string
{
    if (!is_array($limits) || !array_is_list($limits)) return 'departureLimits deve essere un elenco.';
    if (count($limits) > $max) return "Troppi limiti di partenza (max {$max}).";
    foreach ($limits as $l) {
        if (!is_array($l) || array_diff(array_keys($l), ['date', 'length', 'latest']) !== [] || !isset($l['date'], $l['length'], $l['latest'])) return 'Limite di partenza incompleto.';
        if (!configIsValidDMY($l['date'])) return 'Data non valida in departureLimits: ' . json_encode($l['date']);
        if (!in_array($l['length'], CONFIG_ALLOWED_LENGTHS, true)) return 'Lunghezza non consentita in departureLimits: ' . json_encode($l['length']);
        if (!configIsValidTime($l['latest'])) return 'Orario non valido in departureLimits: ' . json_encode($l['latest']);
    }

    return null;
}

/**
 * Check arrivalTimeRestrictions: an object keyed by DD/MM/YYYY, each value a list of allowed
 * arrival-time ranges {start, end}. Shared by the hand-made part and the engine's "auto" part.
 * Returns an error sentence, or null when all is well.
 */
function configValidateTimeRestrictions(mixed $atr): ?string
{
    if (!is_array($atr)) return 'arrivalTimeRestrictions deve essere un oggetto.';
    if (count($atr) > CONFIG_MAX_DATES) return 'Troppe date con restrizioni orarie (max ' . CONFIG_MAX_DATES . ').';
    foreach ($atr as $dateKey => $ranges) {
        if (!configIsValidDMY((string) $dateKey)) return "Chiave data restrizione non valida: {$dateKey}";
        if (!is_array($ranges)) return "Ranges per {$dateKey} deve essere un array.";
        if (count($ranges) > 20) return "Troppe fasce orarie per {$dateKey} (max 20).";
        foreach ($ranges as $r) {
            if (!is_array($r) || !isset($r['start'], $r['end'])) return "Range incompleto per {$dateKey}.";
            if (!configIsValidTime($r['start'])) return "Orario inizio non valido per {$dateKey}: " . json_encode($r['start']);
            if (!configIsValidTime($r['end']))   return "Orario fine non valido per {$dateKey}: " . json_encode($r['end']);
        }
    }

    return null;
}

/** Check a list of DD/MM/YYYY strings. */
function configValidateDates(mixed $dates, string $label): ?string
{
    if (!is_array($dates)) return "{$label} deve essere un array.";
    if (count($dates) > CONFIG_MAX_DATES) return "Troppe date in {$label} (max " . CONFIG_MAX_DATES . ').';
    foreach ($dates as $d) {
        if (!configIsValidDMY($d)) return "Data non valida in {$label}: " . (is_string($d) ? $d : '(non stringa)');
    }

    return null;
}

/**
 * Check "autoDismissed": what the manager deleted from the engine's automatic blocks, so the engine does not
 * write it again. {"dates": ["DD/MM/YYYY"], "hours": ["DD/MM/YYYY"], "lengths": [{startDate, endDate, length}]}
 *   dates   = a date the engine had disabled for every length;
 *   hours   = a date on which the engine had limited the arrival hours;
 *   lengths = length blocks over a period: without times a whole-day block, with startTime/endTime a timed one.
 */
function configValidateDismissed(mixed $d): ?string
{
    if (!is_array($d)) return 'autoDismissed deve essere un oggetto.';
    foreach (array_keys($d) as $k) {
        if (!in_array($k, ['dates', 'hours', 'lengths'], true)) return "Chiave non consentita in autoDismissed: {$k}";
    }
    foreach (['dates', 'hours'] as $key) {
        if (isset($d[$key]) && ($err = configValidateDates($d[$key], "autoDismissed.{$key}")) !== null) return $err;
    }
    if (isset($d['lengths'])) {
        // Times are allowed (both or neither, checked by the shared validator): a dismissal WITH times removes the
        // engine's timed rule for that length and dates; one without times removes a whole-day block.
        if (($err = configValidateLengthRules($d['lengths'], CONFIG_MAX_MANUAL_RULES)) !== null) return $err;
    }

    return null;
}

/**
 * Validate the payload bUI.php receives (the hand-made part).
 * Moved here from bUI.php so there is one definition of "valid". Messages stay in Italian
 * because they reach the user. Returns an error string, or null when valid.
 */
function configValidateManual(array $data): ?string
{
    foreach (array_keys($data) as $k) {
        if (!in_array($k, CONFIG_MANUAL_KEYS, true)) {
            return "Chiave non consentita: {$k}";
        }
    }

    foreach (['arrivalDisabledDates' => 'arrivalDisabledDates', 'departureDisabledDates' => 'departureDisabledDates'] as $key => $label) {
        if (isset($data[$key]) && ($err = configValidateDates($data[$key], $label)) !== null) return $err;
    }

    if (isset($data['globalAvailability']) && $data['globalAvailability'] !== null) {
        $ga = $data['globalAvailability'];
        if (!is_array($ga)) return 'globalAvailability deve essere un oggetto o null.';
        if (!isset($ga['start'], $ga['end'])) return 'globalAvailability richiede start e end.';
        if (!configIsValidTime($ga['start'])) return 'Orario reception inizio non valido: ' . json_encode($ga['start']);
        if (!configIsValidTime($ga['end']))   return 'Orario reception fine non valido: ' . json_encode($ga['end']);
    }

    if (isset($data['arrivalTimeRestrictions']) && ($err = configValidateTimeRestrictions($data['arrivalTimeRestrictions'])) !== null) {
        return $err;
    }

    if (isset($data['autoDismissed']) && ($err = configValidateDismissed($data['autoDismissed'])) !== null) {
        return $err;
    }

    if (isset($data['lengthRestrictions'])) {
        return configValidateLengthRules($data['lengthRestrictions'], CONFIG_MAX_MANUAL_RULES);
    }

    return null;
}

/**
 * Validate the engine's "auto" object: arrivalDisabledDates, lengthRestrictions, lengthPools (free pitches per pool, for group bookings),
 * arrivalTimeRestrictions, arrivalFloors (the manager's ranges the engine took over, same shape), departureLimits (until what time a stay of a length may leave on a date) and a free-text updatedAt. Anything else is refused, so the engine cannot slip a
 * hand-made key (globalAvailability, ...) into the file through this door.
 */
function configValidateAuto(array $auto): ?string
{
    foreach (array_keys($auto) as $k) {
        if (!in_array($k, ['updatedAt', 'arrivalDisabledDates', 'lengthRestrictions', 'arrivalTimeRestrictions', 'arrivalFloors', 'lengthPools', 'departureLimits'], true)) {
            return "Chiave non consentita in auto: {$k}";
        }
    }
    if (isset($auto['arrivalDisabledDates']) && ($err = configValidateDates($auto['arrivalDisabledDates'], 'auto.arrivalDisabledDates')) !== null) {
        return $err;
    }
    if (isset($auto['arrivalTimeRestrictions']) && ($err = configValidateTimeRestrictions($auto['arrivalTimeRestrictions'])) !== null) {
        return $err;
    }
    if (isset($auto['arrivalFloors']) && ($err = configValidateTimeRestrictions($auto['arrivalFloors'])) !== null) {
        return str_replace('arrivalTimeRestrictions', 'arrivalFloors', $err);
    }
    if (isset($auto['lengthPools']) && ($err = configValidatePools($auto['lengthPools'], CONFIG_MAX_POOL_RUNS)) !== null) {
        return $err;
    }
    if (isset($auto['departureLimits']) && ($err = configValidateDepartureLimits($auto['departureLimits'], CONFIG_MAX_DEPARTURE_LIMITS)) !== null) {
        return $err;
    }
    if (isset($auto['lengthRestrictions'])) {
        return configValidateLengthRules($auto['lengthRestrictions'], CONFIG_MAX_AUTO_RULES);
    }

    return null;
}

// ── Reading and writing ───────────────────────────────────

/**
 * Read the whole file as an array. A missing file is an empty config; a file that
 * exists but is not a JSON object throws (fail closed).
 *
 * @return array<string, mixed>
 */
function configRead(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new ConfigStoreException('Cannot read config2.json.');
    }
    if (trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ConfigStoreException('config2.json is not valid JSON: nothing was changed.');
    }

    return $data;
}

/**
 * Locked read-modify-write of the whole file.
 *
 * $change receives the current content and returns the new content. Validation of the
 * new content is the callers' job (configSaveManual / configSaveAuto), because the two
 * writers validate different parts.
 *
 * @param callable(array): array $change
 * @return array The content that was written.
 * @throws ConfigStoreException
 */
function configMutate(string $path, callable $change): array
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        throw new ConfigStoreException('The folder of config2.json does not exist.');
    }

    $lock = fopen($path . '.lock', 'c');
    if ($lock === false) {
        throw new ConfigStoreException('Cannot open the lock file of config2.json.');
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new ConfigStoreException('Cannot lock config2.json.');
        }

        $new = $change(configRead($path));

        // PHP cannot tell an empty JSON object {} from an empty list [] once decoded, and would write
        // [] for both. arrivalTimeRestrictions is an object keyed by date, so keep it an object: a save
        // (by bUI or by the engine) must not change how a hand-made key looks.
        $out = $new;
        if (array_key_exists('arrivalTimeRestrictions', $out) && $out['arrivalTimeRestrictions'] === []) {
            $out['arrivalTimeRestrictions'] = new stdClass();
        }
        foreach (['arrivalTimeRestrictions', 'arrivalFloors'] as $objectKey) {
            if (is_array($out['auto'] ?? null) && array_key_exists($objectKey, $out['auto']) && $out['auto'][$objectKey] === []) {
                $out['auto'][$objectKey] = new stdClass();
            }
        }
        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > CONFIG_MAX_BYTES) {
            throw new ConfigStoreException('config2.json would exceed ' . CONFIG_MAX_BYTES . ' bytes.');
        }

        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $json . "\n") === false) {
            throw new ConfigStoreException('Cannot write the temporary file of config2.json.');
        }
        // On Windows a reader that has the file open can make rename() fail for a moment: retry briefly.
        $renamed = false;
        for ($try = 0; $try < 5 && !$renamed; $try++) {
            $renamed = @rename($tmp, $path);
            if (!$renamed) {
                usleep(100000);
            }
        }
        if (!$renamed) {
            @unlink($tmp);
            throw new ConfigStoreException('Cannot replace config2.json.');
        }

        return $new;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** 'DD/MM/YYYY' -> 'YYYY-MM-DD' (sorts and compares as text). */
function configIso(string $dmy): string
{
    return substr($dmy, 6) . '-' . substr($dmy, 3, 2) . '-' . substr($dmy, 0, 2);
}

/** 'YYYY-MM-DD' -> 'DD/MM/YYYY'. */
function configDmy(string $iso): string
{
    return substr($iso, 8, 2) . '/' . substr($iso, 5, 2) . '/' . substr($iso, 0, 4);
}

/**
 * Forget dismissals that are over, so the lists never reach their caps: a date (or a period) before
 * $oldestKeptIso ('YYYY-MM-DD') can no longer be written by the engine, which only looks forward.
 */
function configPruneDismissed(array $dismissed, string $oldestKeptIso): array
{
    $out = ['dates' => [], 'hours' => [], 'lengths' => []];
    foreach (['dates', 'hours'] as $key) {
        foreach ($dismissed[$key] ?? [] as $dmy) {
            if (configIso($dmy) >= $oldestKeptIso) {
                $out[$key][] = $dmy;
            }
        }
    }
    foreach ($dismissed['lengths'] ?? [] as $rule) {
        if (configIso($rule['endDate']) >= $oldestKeptIso) {
            $out['lengths'][] = $rule;
        }
    }

    return $out;
}

/**
 * Cut the nights a dismissal covers out of one length rule. Returns the pieces that remain (0, 1 or more),
 * each a copy of the rule with new dates. Only dismissals for the same length count.
 *
 * @return array[]
 */
function configSubtractDismissedLengths(array $rule, array $dismissedLengths): array
{
    $pieces = [[configIso($rule['startDate']), configIso($rule['endDate'])]];
    foreach ($dismissedLengths as $d) {
        if ($d['length'] !== $rule['length']) {
            continue;
        }
        if (!empty($d['startTime']) && empty($rule['startTime'])) {
            continue;   // a timed dismissal (any hours) never cuts a whole-day block
        }
        [$from, $to] = [configIso($d['startDate']), configIso($d['endDate'])];
        $next = [];
        foreach ($pieces as [$a, $b]) {
            if ($to < $a || $from > $b) {
                $next[] = [$a, $b];   // no overlap: keep as it is
                continue;
            }
            if ($from > $a) {
                $next[] = [$a, (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d')];   // the part before
            }
            if ($to < $b) {
                $next[] = [(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d'), $b];   // the part after
            }
        }
        $pieces = $next;
    }

    return array_map(fn (array $p): array => ['startDate' => configDmy($p[0]), 'endDate' => configDmy($p[1])] + $rule, $pieces);
}

/**
 * Take the dismissed blocks out of the engine's "auto" object right away, so a deletion in Blocco Date works
 * as soon as it is confirmed (the engine would also drop them at its next run, because it reads the same list).
 */
function configApplyDismissed(array $auto, array $dismissed): array
{
    if (isset($auto['arrivalDisabledDates'])) {
        $auto['arrivalDisabledDates'] = array_values(array_diff($auto['arrivalDisabledDates'], $dismissed['dates'] ?? []));
    }
    if (isset($auto['arrivalTimeRestrictions'])) {
        $auto['arrivalTimeRestrictions'] = array_diff_key($auto['arrivalTimeRestrictions'], array_flip($dismissed['hours'] ?? []));
        if ($auto['arrivalTimeRestrictions'] === []) {
            unset($auto['arrivalTimeRestrictions']);
        }
    }
    if (isset($auto['arrivalFloors'])) {
        $auto['arrivalFloors'] = array_diff_key($auto['arrivalFloors'], array_flip($dismissed['hours'] ?? []));
        if ($auto['arrivalFloors'] === []) {
            unset($auto['arrivalFloors']);
        }
    }
    if (isset($auto['lengthRestrictions'])) {
        $rules = [];
        foreach ($auto['lengthRestrictions'] as $rule) {
            foreach (configSubtractDismissedLengths($rule, $dismissed['lengths'] ?? []) as $piece) {
                $rules[] = $piece;
            }
        }
        $auto['lengthRestrictions'] = $rules;
    }

    return $auto;
}

/**
 * Replace the HAND-MADE part with $manual and keep "auto" untouched, except for what the manager dismissed.
 * Called only by bUI.php. $manual must already have passed configValidateManual().
 *
 * What the manager deleted from the automatic blocks arrives as $manual['autoDismissed']. It is stored (hand-made
 * part: the engine reads it and never writes it) and applied to "auto" immediately. Finished dismissals are dropped.
 */
function configSaveManual(string $path, array $manual): array
{
    return configMutate($path, static function (array $file) use ($manual): array {
        $new = $manual;
        if (isset($new['autoDismissed'])) {
            $new['autoDismissed'] = configPruneDismissed($new['autoDismissed'], date('Y-m-d', strtotime('-1 day')));
        }
        if (isset($file['auto'])) {
            // the engine's blocks survive a save from bUI, minus the ones the manager just deleted
            $new['auto'] = isset($new['autoDismissed']) ? configApplyDismissed($file['auto'], $new['autoDismissed']) : $file['auto'];
        }

        return $new;
    });
}

/**
 * Replace "auto" with $auto and keep everything else untouched.
 * Called only by the pitch engine. This is the ONLY door through which the engine
 * writes config2.json, so it can only ever add or remove automatic blocks...
 *
 * ...with ONE exception, the manager's rule for arrival hours: when guests extend their stay and the space comes
 * later than the manager allowed, the engine moves the manager's range FORWARD. For every date in $takeOverDates the manager's range
 * for that date is removed from the hand-made part, in the same locked write that puts the stricter range
 * into "auto" (so there is no moment when neither exists). Nothing else of the manager's can be touched here:
 * each date must carry a range AND the record of the original (arrivalFloors) in $auto, or the call is refused.
 *
 * @param string[] $takeOverDates 'DD/MM/YYYY' dates whose hand-made arrival range the engine replaces.
 * @throws ConfigStoreException when $auto is invalid, a takeover date is not backed by $auto, or the file cannot be written.
 */
function configSaveAuto(string $path, array $auto, array $takeOverDates = []): array
{
    $err = configValidateAuto($auto);
    if ($err !== null) {
        throw new ConfigStoreException("Invalid automatic section: {$err}");
    }
    foreach ($takeOverDates as $date) {
        if (!is_string($date) || !isset($auto['arrivalTimeRestrictions'][$date], $auto['arrivalFloors'][$date])) {
            throw new ConfigStoreException('Refused: a hand-made range can be replaced only on a date where "auto" has the stricter range and the original.');
        }
    }

    return configMutate($path, static function (array $file) use ($auto, $takeOverDates): array {
        $file['auto'] = $auto;
        foreach ($takeOverDates as $date) {
            if (is_array($file['arrivalTimeRestrictions'] ?? null)) {
                unset($file['arrivalTimeRestrictions'][$date]);   // the manager's range for this one date, nothing else
            }
        }

        return $file;
    });
}

/**
 * Intersection of two lists of allowed time ranges {start, end} (inclusive, 'HH:MM' strings).
 * A time is allowed by the result when BOTH lists allow it. Empty result = no time is allowed.
 *
 * @return array<int, array{start: string, end: string}>
 */
function configIntersectRanges(array $a, array $b): array
{
    $out = [];
    foreach ($a as $x) {
        foreach ($b as $y) {
            $start = max($x['start'], $y['start']);
            $end   = min($x['end'], $y['end']);
            if ($start <= $end) {
                $out[] = ['start' => $start, 'end' => $end];
            }
        }
    }

    return $out;
}

/**
 * The flat view the public form expects: hand-made entries first, then automatic ones.
 * Dates are de-duplicated; globalAvailability is hand-made only. The "auto" key itself is not exposed.
 *
 * arrivalTimeRestrictions: a date the engine restricts keeps the engine's ranges; if the manager also set ranges
 * for that date, an arrival must satisfy both (intersection). When nothing is left (disjoint ranges) the form
 * would read an empty list as "no restriction", so the date is added to arrivalDisabledDates instead.
 *
 * @return array<string, mixed>
 */
function configMerged(array $file): array
{
    $auto = is_array($file['auto'] ?? null) ? $file['auto'] : [];
    $out  = $file;
    unset($out['auto'], $out['autoDismissed']);   // internal bookkeeping: the form does not need either

    foreach (['arrivalDisabledDates', 'departureDisabledDates'] as $key) {
        $out[$key] = array_values(array_unique(array_merge(
            is_array($file[$key] ?? null) ? $file[$key] : [],
            is_array($auto[$key] ?? null) ? $auto[$key] : []
        )));
    }
    $out['lengthRestrictions'] = array_merge(
        is_array($file['lengthRestrictions'] ?? null) ? $file['lengthRestrictions'] : [],
        is_array($auto['lengthRestrictions'] ?? null) ? $auto['lengthRestrictions'] : []
    );

    // Free pitches per pool: automatic only (nothing is hand-made), passed through when the engine wrote any.
    if (is_array($auto['lengthPools']['nights'] ?? null) && $auto['lengthPools']['nights'] !== []) {
        $out['lengthPools'] = $auto['lengthPools'];
    }

    // Departure limits: automatic only (nothing is hand-made), passed through when the engine wrote any.
    if (is_array($auto['departureLimits'] ?? null) && $auto['departureLimits'] !== []) {
        $out['departureLimits'] = $auto['departureLimits'];
    }

    $merged     = is_array($file['arrivalTimeRestrictions'] ?? null) ? $file['arrivalTimeRestrictions'] : [];
    $autoRanges = is_array($auto['arrivalTimeRestrictions'] ?? null) ? $auto['arrivalTimeRestrictions'] : [];
    foreach ($autoRanges as $date => $ranges) {
        $byHand = $merged[$date] ?? [];
        $both   = $byHand === [] ? $ranges : configIntersectRanges($byHand, $ranges);   // [] by hand = no restriction by hand
        if ($both === []) {
            $out['arrivalDisabledDates'][] = $date;
            unset($merged[$date]);
        } else {
            $merged[$date] = $both;
        }
    }
    $out['arrivalDisabledDates'] = array_values(array_unique($out['arrivalDisabledDates']));
    if ($autoRanges !== [] || array_key_exists('arrivalTimeRestrictions', $file)) {
        $out['arrivalTimeRestrictions'] = $merged;
    }

    return $out;
}
