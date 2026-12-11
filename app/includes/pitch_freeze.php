<?php
declare(strict_types=1);

// ============================================================
//  pitch_freeze.php — "Frozen" pitches: kept out of the automatic assignment
//  Location : app/includes/pitch_freeze.php
//
//  What a freeze is
//    The manager marks pitch P as frozen for a period [from, to) (or until
//    removed), optionally repeating every week. While a freeze is active the
//    pitch is EMPTIED:
//      • the engine never offers P to any reservation during the period;
//      • a reservation that already sits on P during the period is MOVED to
//        another pitch (or left without one when nothing fits).
//    This holds for every kind of freeze: dated, "until removed" and weekly.
//    There is no way to pin a reservation to a pitch with a freeze. Guests
//    already on site (registrati, stanziali, rimessaggi) are the exception:
//    they are physically there and never move.
//
//  Where it is stored
//    A small JSON file, not a database column, so no table of the
//    production database is touched. Same idea as config2.json:
//        { "frozen": [ { "id": "a1b2c3d4e5f6", "pitch": 12,
//                        "from": "2030-07-01", "to": "2030-07-05",
//                        "note": "Rossi, booked by phone",
//                        "created": "2030-06-20 09:15:00" } ] }
//    "to": null means "until the manager removes it".
//
//  Rules that prevent mistakes (each one has a reason):
//    • Fail closed. A file that exists but cannot be understood makes
//      pitchFreezeLoad() throw. The engine then aborts and writes nothing.
//      If it ignored the broken file it would silently move the clients the
//      manager froze. A MISSING file simply means "no freezes".
//    • Half-open dates [from, to), like the stay overlap rule: a client
//      leaving on `to` does not block the next arrival on that day.
//    • Expired entries are ignored when read (pitchFreezeActive) but never
//      deleted by the engine: the engine stays read-only on this file.
//    • Writes take a lock, write a temporary file and rename() it over the
//      real one, so a reader sees the old file or the new one, never half.
//    • Everything is validated on save (pitch 1-49, real dates, end after
//      start, capped note length and entry count).
//
//  Pure except for the three functions that touch the file
//  (pitchFreezeLoad, pitchFreezeMutate, pitchFreezePath). Tests:
//  tests/pitch_freeze_test.php.
//
//  Provides:
//    • pitchFreezePath()          — where the file lives
//    • pitchFreezeValidate()      — check a list of entries
//    • pitchFreezeLoad()          — read the file (fail closed)
//    • pitchFreezeMutate()        — locked read-modify-write
//    • pitchFreezeActive()        — drop expired entries
//    • pitchFreezeForBrowser()    — entries plus an `expired` flag, for the map page
//    • pitchFreezeAsFixedStays()  — entries as "fixed stays" for the allocator
// ============================================================

require_once __DIR__ . '/pitch_rules.php';

/** Hard caps, in the spirit of bUI.php::validatePayload. */
const PITCH_FREEZE_MAX_ENTRIES = 200;
const PITCH_FREEZE_MAX_NOTE    = 120;
const PITCH_FREEZE_MAX_BYTES   = 262144;   // 256 KB, the same cap as config2.json

/** Raised when the file exists but cannot be trusted. Callers must not carry on. */
final class PitchFreezeException extends RuntimeException
{
    /**
     * Cause codes (the exception's "code"), so the cause can be told apart in code and tests. The manager never
     * sees them: the screen shows one generic sentence and the detail goes to the server log. 0 = anything else.
     */
    public const STORAGE  = 1;   // the folder exists but a write step failed for a reason PHP did not make clear
    public const FILE     = 2;   // the saved file is too big, unreadable, not JSON, or the wrong shape
    public const TOO_MANY = 3;   // more entries than PITCH_FREEZE_MAX_ENTRIES
    public const MISSING  = 4;   // the folder is not where the code looks for it, and cannot be created
    public const DENIED   = 5;   // the folder exists but the web server's account may not create or change files in it
}

/**
 * Sort a failed file operation into "permission refused" or "not found", from the text PHP recorded
 * (error_get_last()). PHP takes these words from the operating system, so they are the same on Windows and Linux:
 * "Permission denied" / "Access is denied" and "No such file or directory".
 *
 * @param array|null $lastError The value of error_get_last() right after the failed call.
 */
function pitchFreezeStorageCause(?array $lastError): int
{
    $text = strtolower((string) ($lastError['message'] ?? ''));
    if (str_contains($text, 'permission denied') || str_contains($text, 'access is denied')) {
        return PitchFreezeException::DENIED;
    }
    if (str_contains($text, 'no such file')) {
        return PitchFreezeException::MISSING;
    }

    return PitchFreezeException::STORAGE;
}

/** Name of the folder, inside GESTIONALE_ROOT, that holds the files this application writes at run time. */
const PITCH_FREEZE_DIR = 'gestionale_data';

/**
 * Where the freeze file lives.
 *
 * Default: GESTIONALE_ROOT/gestionale_data/pitch_freezes.json. The file is WRITTEN by the web server's
 * account (map sidebar), and saving needs the right to create files (lock, temporary file, rename).
 * GESTIONALE_ROOT also holds db.env and every other project of the domain, so granting write access
 * there would be far too wide. A folder of its own lets the manager give the web account write access to
 * that folder ONLY. The folder must be created by hand (the web account cannot create it in the root),
 * and it should carry a web.config that denies all HTTP access (README, "Frozen pitches").
 * The environment variable GESTIONALE_PITCH_FREEZES overrides the whole path (tests).
 */
function pitchFreezePath(): string
{
    $override = getenv('GESTIONALE_PITCH_FREEZES');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    if (!defined('GESTIONALE_ROOT')) {
        throw new PitchFreezeException('GESTIONALE_ROOT is not defined: cannot locate pitch_freezes.json.');
    }

    return GESTIONALE_ROOT . DIRECTORY_SEPARATOR . PITCH_FREEZE_DIR . DIRECTORY_SEPARATOR . 'pitch_freezes.json';
}

/** 'YYYY-MM-DD' that is a real calendar date? (rejects 2030-02-31) */
function pitchFreezeIsDate(mixed $value): bool
{
    if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
        return false;
    }

    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * Check a list of entries and return the cleaned list.
 *
 * Unknown keys are dropped; every required key is checked. The first problem
 * throws, with a message that names the entry, so a hand-edited file can be fixed.
 *
 * @param  array[] $entries
 * @return array[] Cleaned entries: id, pitch, from, to, note, created.
 * @throws PitchFreezeException
 */
function pitchFreezeValidate(array $entries): array
{
    if (count($entries) > PITCH_FREEZE_MAX_ENTRIES) {
        throw new PitchFreezeException('Too many entries (maximum ' . PITCH_FREEZE_MAX_ENTRIES . ').', PitchFreezeException::TOO_MANY);
    }

    $clean = [];
    $ids   = [];
    foreach (array_values($entries) as $i => $e) {
        $where = 'entry #' . ($i + 1);
        if (!is_array($e)) {
            throw new PitchFreezeException("{$where}: not an object.");
        }

        $id = $e['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-f0-9]{12}$/', $id) !== 1) {
            throw new PitchFreezeException("{$where}: bad or missing id.");
        }
        if (isset($ids[$id])) {
            throw new PitchFreezeException("{$where}: duplicate id {$id}.");
        }
        $ids[$id] = true;

        $pitch = $e['pitch'] ?? null;
        if (!is_int($pitch) || $pitch < 1 || $pitch > 49) {
            throw new PitchFreezeException("{$where}: pitch must be an integer from 1 to 49.");
        }

        $from = $e['from'] ?? null;
        if (!pitchFreezeIsDate($from)) {
            throw new PitchFreezeException("{$where}: 'from' must be a valid date YYYY-MM-DD.");
        }

        $to = $e['to'] ?? null;
        if ($to !== null && !pitchFreezeIsDate($to)) {
            throw new PitchFreezeException("{$where}: 'to' must be a valid date YYYY-MM-DD or null.");
        }
        // Strictly after: [from, from) is empty and would freeze nothing.
        // Strings in this format compare in chronological order.
        if ($to !== null && $to <= $from) {
            throw new PitchFreezeException("{$where}: 'to' must be after 'from'.");
        }

        // Optional weekly repeat. Absent or null = the plain freeze of before (the whole period, every day).
        $repeat = null;
        if (array_key_exists('repeat', $e) && $e['repeat'] !== null) {
            $repeat = pitchFreezeValidateRepeat($e['repeat'], $where);
        }

        $note = $e['note'] ?? '';
        if (!is_string($note) || mb_strlen($note) > PITCH_FREEZE_MAX_NOTE) {
            throw new PitchFreezeException("{$where}: note must be text of at most " . PITCH_FREEZE_MAX_NOTE . ' characters.');
        }
        // Control characters (newlines, tabs, NUL) have no place in a one-line note.
        $note = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note) ?? '');

        $created = $e['created'] ?? '';
        if (!is_string($created) || strlen($created) > 19) {
            throw new PitchFreezeException("{$where}: bad 'created'.");
        }

        $entry = [
            'id'      => $id,
            'pitch'   => $pitch,
            'from'    => $from,
            'to'      => $to,
            'note'    => $note,
            'created' => $created,
        ];
        if ($repeat !== null) {
            $entry['repeat'] = $repeat;   // the key exists only for weekly entries, so files written before this feature stay valid as they are
        }
        $clean[] = $entry;
    }

    return $clean;
}

/** 'HH:MM' (00:00 to 23:59) -> minutes since midnight, or null when it is not such a time. */
function pitchFreezeTimeToMinutes(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $m) !== 1) {
        return null;
    }

    return (int) $m[1] * 60 + (int) $m[2];
}

/**
 * Check the weekly repeat of one entry.
 *
 *   {"days": [7], "start": "08:30", "end": "14:15"}   every Sunday from 08:30 to 14:15
 *   {"days": [6, 7], "start": null, "end": null}      every Saturday and Sunday, the whole day
 *
 * days: ISO weekdays, 1 = Monday ... 7 = Sunday. start and end are both given (start before end, same day)
 * or both null (the whole day, from 00:00 to 00:00 of the next day).
 *
 * @return array{days: int[], start: ?string, end: ?string}
 * @throws PitchFreezeException
 */
function pitchFreezeValidateRepeat(mixed $repeat, string $where): array
{
    if (!is_array($repeat) || !is_array($repeat['days'] ?? null) || $repeat['days'] === []) {
        throw new PitchFreezeException("{$where}: repeat needs a non-empty list of weekdays.");
    }
    $days = [];
    foreach ($repeat['days'] as $day) {
        if (!is_int($day) || $day < 1 || $day > 7) {
            throw new PitchFreezeException("{$where}: repeat weekdays must be integers from 1 (Monday) to 7 (Sunday).");
        }
        $days[$day] = true;
    }
    $days = array_keys($days);
    sort($days);

    $start = $repeat['start'] ?? null;
    $end   = $repeat['end'] ?? null;
    if ($start === null && $end === null) {
        return ['days' => $days, 'start' => null, 'end' => null];
    }
    $startMin = pitchFreezeTimeToMinutes($start);
    $endMin   = pitchFreezeTimeToMinutes($end);
    if ($startMin === null || $endMin === null) {
        throw new PitchFreezeException("{$where}: repeat start and end must both be HH:MM, or both empty for the whole day.");
    }
    if ($endMin <= $startMin) {
        throw new PitchFreezeException("{$where}: repeat end must be after its start (within the same day).");
    }

    return ['days' => $days, 'start' => $start, 'end' => $end];
}

/**
 * Read the freeze file.
 *
 * Missing file: no freezes (empty list). Present but unreadable, not JSON, or
 * failing validation: throws (fail closed, see the file header).
 *
 * @return array[] Validated entries.
 * @throws PitchFreezeException
 */
function pitchFreezeLoad(string $path): array
{
    if (!file_exists($path)) {
        return [];
    }
    if (filesize($path) > PITCH_FREEZE_MAX_BYTES) {
        throw new PitchFreezeException('pitch_freezes.json is too large.', PitchFreezeException::FILE);
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new PitchFreezeException('pitch_freezes.json cannot be read.', PitchFreezeException::FILE);
    }
    if (trim($raw) === '') {
        return [];   // an empty file is the same as no file
    }

    try {
        $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new PitchFreezeException('pitch_freezes.json is not valid JSON: ' . $e->getMessage(), PitchFreezeException::FILE);
    }
    if (!is_array($data) || !isset($data['frozen']) || !is_array($data['frozen'])) {
        throw new PitchFreezeException("pitch_freezes.json must be an object with a 'frozen' list.", PitchFreezeException::FILE);
    }

    return pitchFreezeValidate($data['frozen']);
}

/**
 * Change the list under a lock: read, apply $change, validate, write.
 *
 * Why one function for the whole cycle: if "read" and "write" were separate
 * calls, two people saving at the same moment could both read the old list
 * and the second write would erase the first one's change ("lost update").
 * The lock (flock on a separate .lock file) makes the second wait.
 *
 * Why a temporary file and rename(): rename() swaps the file in one step, so
 * the engine, which does not take the lock, never reads a half-written file.
 *
 * @param callable(array[]): array[] $change Receives the current entries, returns the new ones.
 * @return array[] The entries as saved.
 * @throws PitchFreezeException when the file is broken, the result is invalid, or the write fails.
 */
function pitchFreezeMutate(string $path, callable $change): array
{
    // Every failing step below records what PHP itself reported (error_get_last) in the exception message,
    // which the caller writes to the server log, and uses the same text to tell "not found" from "permission refused".
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new PitchFreezeException('The folder of pitch_freezes.json does not exist and cannot be created.', PitchFreezeException::MISSING);
    }

    error_clear_last();
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false) {
        $last = error_get_last();
        throw new PitchFreezeException('Cannot open the lock file: ' . ($last['message'] ?? 'no PHP message'), pitchFreezeStorageCause($last));
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new PitchFreezeException('Cannot lock pitch_freezes.json.', PitchFreezeException::STORAGE);
        }

        // A broken existing file stops here: we never overwrite what we cannot read.
        $new = pitchFreezeValidate($change(pitchFreezeLoad($path)));

        $json = json_encode(['frozen' => $new], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tmp  = $path . '.tmp';
        error_clear_last();
        if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
            $last = error_get_last();
            @unlink($tmp);
            throw new PitchFreezeException('Cannot write pitch_freezes.json: ' . ($last['message'] ?? 'no PHP message'), pitchFreezeStorageCause($last));
        }

        return $new;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Entries that still matter at $now: not yet expired.
 *
 * An entry ends at 00:00 of its `to` date (half-open). `to` null never ends.
 * Expired entries are left in the file; the manager removes them from the map page.
 *
 * @param array[] $entries Validated entries.
 * @param string  $now     'YYYY-MM-DD HH:MM:SS'
 * @return array[]
 */
function pitchFreezeActive(array $entries, string $now): array
{
    return array_values(array_filter(
        $entries,
        fn (array $e): bool => $e['to'] === null || ($e['to'] . ' 00:00:00') > $now
    ));
}

/**
 * The list as the map page shows it: every entry plus an `expired` flag.
 * The server decides "expired" (with its own clock and timezone), so the
 * browser never has to guess it from the user's computer date.
 *
 * @param array[] $entries Validated entries.
 * @return array[]
 */
function pitchFreezeForBrowser(array $entries, string $now): array
{
    $activeIds = array_column(pitchFreezeActive($entries, $now), 'id');

    return array_map(fn (array $e): array => $e + ['expired' => !in_array($e['id'], $activeIds, true)], $entries);
}

/** Longest span of days pitchFreezeWindows() will expand; a guard against a runaway loop. */
const PITCH_FREEZE_MAX_SPAN_DAYS = 800;

/**
 * Turn active freezes into concrete closed windows.
 *
 * A one-off entry is ONE window: [from 00:00, to 00:00), open-ended when `to` is null. It is returned whole,
 * whatever the range asked for, exactly as before weekly repeats existed.
 *
 * A weekly entry is one window per matching day inside BOTH its own period (from <= day < to) and the range
 * asked for. On each selected weekday the pitch is closed from `start` to `end`, or the whole day (00:00 to
 * 00:00 of the next day) when the repeat has no hours. Windows are half-open: a stay may end exactly when a
 * window starts and another may begin exactly when it ends.
 *
 * @param array[] $active   Output of pitchFreezeActive().
 * @param string  $fromDay  First day of the range, 'YYYY-MM-DD' (inclusive). Only weekly entries are cut to the range.
 * @param string  $toDay    End of the range, 'YYYY-MM-DD' (exclusive).
 * @return array[] Each: pitch, start 'Y-m-d H:i:s', end ('Y-m-d H:i:s' or null = never ends), id, recurring (bool).
 */
function pitchFreezeWindows(array $active, string $fromDay, string $toDay): array
{
    $windows = [];
    foreach ($active as $e) {
        if (!isset($e['repeat'])) {
            $windows[] = [
                'pitch' => $e['pitch'], 'id' => $e['id'], 'recurring' => false,
                'start' => $e['from'] . ' 00:00:00',
                'end'   => $e['to'] === null ? null : $e['to'] . ' 00:00:00',
            ];
            continue;
        }

        $first = max($e['from'], $fromDay);
        $last  = $e['to'] === null ? $toDay : min($e['to'], $toDay);   // exclusive
        $day   = new DateTimeImmutable($first);
        $stop  = new DateTimeImmutable($last);
        if ($day->diff($stop)->days > PITCH_FREEZE_MAX_SPAN_DAYS) {
            $stop = $day->modify('+' . PITCH_FREEZE_MAX_SPAN_DAYS . ' days');
        }
        for (; $day < $stop; $day = $day->modify('+1 day')) {
            if (!in_array((int) $day->format('N'), $e['repeat']['days'], true)) {
                continue;
            }
            $date    = $day->format('Y-m-d');
            $wholeDay = $e['repeat']['start'] === null;
            $windows[] = [
                'pitch' => $e['pitch'], 'id' => $e['id'], 'recurring' => true,
                'start' => $date . ' ' . ($wholeDay ? '00:00' : $e['repeat']['start']) . ':00',
                'end'   => $wholeDay ? $day->modify('+1 day')->format('Y-m-d') . ' 00:00:00' : $date . ' ' . $e['repeat']['end'] . ':00',
            ];
        }
    }

    return $windows;
}

/**
 * Active freezes as "fixed stays" for PitchAllocator: stays that never move
 * and that block their pitch for everybody else.
 *
 * Every stay carries `frozen => true`, so the availability step can tell a closed window from a guest and
 * count a night as busy when no guest could sleep it (pitch_availability.php, availabilityWindowStays).
 *
 * @param array[] $active  Output of pitchFreezeActive().
 * @param string  $fromDay First day weekly entries are expanded from, 'YYYY-MM-DD'.
 * @param string  $toDay   End (exclusive) of that range.
 * @return array[] Each ['pitch', 'arrival', 'departure' (null = no end), 'power', 'frozen', 'recurring'].
 */
function pitchFreezeAsFixedStays(array $active, string $fromDay, string $toDay): array
{
    $stays = [];
    foreach (pitchFreezeWindows($active, $fromDay, $toDay) as $w) {
        $stays[] = [
            'pitch'     => $w['pitch'],
            'arrival'   => $w['start'],
            'departure' => $w['end'],
            'power'     => false,
            'frozen'    => true,
            'recurring' => $w['recurring'],
        ];
    }

    return $stays;
}
