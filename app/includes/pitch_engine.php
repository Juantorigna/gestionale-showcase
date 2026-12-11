<?php
declare(strict_types=1);

// ============================================================
//  pitch_engine.php — Read the database, decide pitches (DRY RUN)
//  Location : app/includes/pitch_engine.php
//
//  Stages 1-2 of the engine workflow (see README):
//    1. READ   the four live tables and split the reservations into
//              "fixed" (never moved) and "movable" (the engine decides).
//    2. DECIDE ask PitchAllocator for a pitch for every movable one.
//
//  By default this NEVER WRITES: the connection is read-only and the run only
//  prints what it WOULD do. Two extra flags exist for visual testing, and
//  both are refused unless the database is a local dev one (host localhost,
//  name ending _dev):
//      --write   save the decisions into prenotazioni.Piazzola; reservations moved from
//                one pitch to another also get the plate "Moved from <old pitch>" (test aid, original plate lost)
//      --undo    remove every pitch the engine wrote, restoring NULL
//  The command line never writes to production. Production writes happen only through
//  engineRun(..., ['write' => true]) called by main/api/auto_assign.php (the Apps Script timer),
//  which authenticates the request first (app/includes/automation.php).
//
//  Run from the command line (not web-reachable: app/ is denied by IIS):
//      php app/includes/pitch_engine.php [--now="2030-01-01 10:00"] [--only-open] [--changes-only] [--explain=ID]
//                                        [--from-scratch] [--keep-manual] [--show-fixed] [--write | --undo]   (dev database only)
//
//  --from-scratch ignore the pitches reservations hold now and recompute everything freely.
//                 Default is STABLE: a reservation keeps its pitch unless it is no longer
//                 valid or a move makes the whole allocation better (comparison/testing only).
//  --keep-manual  legacy protection: a pitch the engine did not write itself stays
//                 fixed. Without it EVERY reservation in prenotazioni is movable.
//
//  Which database it reads: the one in GESTIONALE_ROOT/db.env. In the dev
//  environment: GESTIONALE_ROOT=$PWD/dev/.root (see README).
//
//  What is "fixed" (never moved, because it represents reality):
//    • every row of registrati, stanziali, rimessaggi (guests on site);
//    • a frozen pitch during its period (set by the manager from mappa.php, stored in
//      pitch_freezes.json, see pitch_freeze.php): nobody gets it, and a reservation
//      already on it is MOVED elsewhere (the pitch is emptied). A broken freeze file
//      stops the run (exit code 2).
//  What is "movable" (recomputed on every run to reach the best allocation):
//    • every prenotazioni row with Active='Y', whoever set its pitch.
//    Exception, only with --keep-manual: a pitch the engine did not write itself.
//
//  Provides:
//    • engineRun()    — one complete run (lock, read, decide, verify, save, availability); used by the CLI and the web endpoint
//    • engineLoad()   — read and classify (also warns about human-set pitches that break the length rules)
//    • engineDecide() — allocate
//    • engineVerify() — independent consistency check of the result
//    • engineExplain() — why one reservation got its pitch
//    • engineWrite()   — save decisions (dev only for now)
//    • engineUndo()    — remove the engine's pitches (dev only for now)
//    • engineAvailability() — stages 3-4: blocked dates/lengths into the "auto" part of config2.json
//
//  Stages 3-4 run at the END of every run, after the decisions are final (and saved, with --write):
//  the dry run prints what it would block, --write also saves it into the "auto" section of
//  config2.json (see config_store.php). The engine never touches the hand-made blocks of bUI.php.
//  Besides whole-day blocks it writes ARRIVAL HOURS (auto.arrivalTimeRestrictions): on a day when guests
//  are still on the pitches at reception opening, arrivals are accepted only from the time at which a length passes
//  the night rule on the pitches already empty (an own pitch empty, or more than one next-size pitch), until reception closes (pitch_availability.php, "The second rule").
//  It reads globalAvailability start/end for that. The manager's hand-made blocks are read too, to avoid
//  writing what the manager already has; the engine never deletes them, EXCEPT the manager's arrival range for a date when
//  guests extend their stay and the space comes later than the manager allowed: then it moves that range forward
//  (the manager's range goes, the stricter one appears in "auto", the manager's original is recorded so it never goes earlier).
// ============================================================

require_once __DIR__ . '/pitch_allocator.php';
require_once __DIR__ . '/pitch_freeze.php';
require_once __DIR__ . '/pitch_availability.php';
require_once __DIR__ . '/config_store.php';

/** Minutes added to "now" when a past departure/arrival is pushed forward (as in mappa.php). */
const ENGINE_PUSH_MINUTES = 5;

/**
 * Does a pitch set BY HAND break the length rules?
 *
 * Used for guests on site, whom the engine can never move: silence would hide a
 * possible mistake (an 8 m camper on a 5.5 m pitch). This returns a sentence for the
 * report, or null when the placement is fine.
 */
function engineFitWarning(string $label, ?float $declaredLength, int $pitch): ?string
{
    $inventory = pitchInventory();
    $effective = effectiveLengthTenths($declaredLength);
    if ($effective === null || !isset($inventory[$pitch])) {
        return null;
    }
    $p = $inventory[$pitch];

    if ($p['length'] < $effective) {
        return sprintf('%s: %.1f m vehicle on pitch %d, which holds at most %.1f m',
            $label, $declaredLength, $pitch, $p['length'] / 10);
    }
    if ($p['protected'] && $effective < 75 && !pitchOverflowException($effective, $pitch)) {   // 7.2/7.4 m on a 9 m pitch is the manager's exception
        return sprintf('%s: %.1f m vehicle on pitch %d, reserved for 7.5 m and above',
            $label, $declaredLength, $pitch);
    }

    return null;
}

/**
 * Locked reservations that share their pitch, at the same time, with another fixed stay.
 *
 * Pure (no database), so tests/pitch_lock_test.php can call it directly.
 * Two stays overlap with the usual half-open rule [arrival, departure): a guest leaving at 10:00 does not
 * clash with one arriving at 10:00. A null departure means "no end" (a freeze until removed, a stanziale).
 * Every pair is reported once, also when both sides are locked.
 *
 * @param array[] $fixed       Every fixed stay: pitch, arrival, departure, optionally frozen => true.
 * @param array[] $lockedStays [['label' => 'prenotazioni CODE', 'index' => key of its stay in $fixed], ...]
 * @return string[] One message per clash.
 */
function engineLockClashes(array $fixed, array $lockedStays): array
{
    $overlap = static function (array $x, array $y): bool {
        $xEndsAfterYStarts = $x['departure'] === null || $x['departure'] > $y['arrival'];
        $yEndsAfterXStarts = $y['departure'] === null || $y['departure'] > $x['arrival'];
        return $xEndsAfterYStarts && $yEndsAfterXStarts;
    };
    $labelByIndex = array_column($lockedStays, 'label', 'index');

    $messages = [];
    $reported = [];   // "i-j" pairs already reported, so two locked stays do not produce the message twice
    foreach ($lockedStays as $locked) {
        $i    = $locked['index'];
        $mine = $fixed[$i];
        foreach ($fixed as $j => $other) {
            if ($j === $i || $other['pitch'] !== $mine['pitch'] || !$overlap($mine, $other)) {
                continue;
            }
            $pair = min($i, $j) . '-' . max($i, $j);
            if (isset($reported[$pair])) {
                continue;
            }
            $reported[$pair] = true;

            if ($other['frozen'] ?? false) {
                $what = 'a freeze of that pitch';
            } elseif (isset($labelByIndex[$j])) {
                $what = "{$labelByIndex[$j]} (also locked there)";
            } else {
                $what = 'a guest on site';
            }
            $messages[] = sprintf('%s: locked on pitch %d, but %s overlaps its stay. Nothing was moved: decide by hand.',
                $locked['label'], $mine['pitch'], $what);
        }
    }

    return $messages;
}

/**
 * Read the database and classify every stay.
 *
 * Fixed: every guest in registrati, stanziali, rimessaggi (they are physically on site), and every
 *        reservation staff locked on its pitch (prenotazioni.`Pitch Locked` = 'Y').
 * Movable: every other active reservation in prenotazioni, whoever set its pitch.
 *
 * @param bool $keepManual Legacy protection: a reservation whose pitch was not written
 *        by the engine (not recorded in auto_assignments) stays fixed.
 * @param array[] $freezes Validated entries of pitch_freezes.json (see pitch_freeze.php). The caller
 *        loads them with pitchFreezeLoad(), which throws on a broken file, so a run never starts
 *        with freezes it could not read. Only the entries still active at $now count.
 *
 * @return array{movable: array[], fixed: array[], skipped: string[],
 *               warnings: string[], fixedReservations: array[], rows: array, autoTable: bool,
 *               freezes: array[]}
 */
function engineLoad(PDO $pdo, DateTimeImmutable $now, bool $keepManual = false, array $freezes = []): array
{
    $nowStr  = $now->format('Y-m-d H:i:s');
    $pushed  = $now->modify('+' . ENGINE_PUSH_MINUTES . ' minutes')->format('Y-m-d H:i:s');
    $fixed    = [];
    $skipped  = [];
    $warnings = [];
    $fixedReservations = [];   // reservations kept fixed: locked by staff, or set by hand under --keep-manual
    $lockedStays       = [];   // the fixed stays of locked reservations, checked for clashes after the loop

    // ── Frozen pitches: closed to everybody else during their period ──
    // They enter the allocator as fixed stays, exactly like a guest on site:
    // the pitch is simply not available in that period.
    // A weekly freeze ("every Sunday 08:30-14:15") is expanded into one window per Sunday, from today as far as
    // the availability horizon plus a margin for long stays. Past days are not needed: no movable reservation starts before now.
    $activeFreezes = pitchFreezeActive($freezes, $nowStr);
    $freezeFrom    = $now->format('Y-m-d');
    $freezeTo      = $now->modify('+' . (AVAILABILITY_HORIZON_NIGHTS + 10) . ' days')->format('Y-m-d');
    foreach (pitchFreezeAsFixedStays($activeFreezes, $freezeFrom, $freezeTo) as $stay) {
        $fixed[] = $stay;
    }

    // ── Guests on site: always fixed ──────────────────────────
    // registrati and rimessaggi: a departure in the past means the guest is
    // still here, so the stay is extended to "now + 5 minutes" (same as mappa.php).
    // Per table: [extend a past departure?, has a Lunghezza column?]. rimessaggi has no
    // length column in the reconstructed schema, so no fit warning is possible there.
    $onSite = ['registrati' => [true, true], 'stanziali' => [false, true], 'rimessaggi' => [true, false]];
    foreach ($onSite as $table => [$pushDeparture, $hasLength]) {
        $lengthColumn = $hasLength ? 'Lunghezza' : 'NULL AS Lunghezza';
        $rows = $pdo->query(
            "SELECT `Registration Code` AS code, Piazzola, Corrente, {$lengthColumn},
                    `Arrival DateTime` AS a, `Departure DateTime` AS d
               FROM `{$table}`
              WHERE Active = 'Y' AND Piazzola IS NOT NULL"
        )->fetchAll();

        foreach ($rows as $row) {
            if ($row['a'] === null) {
                $skipped[] = "{$table} {$row['code']}: no arrival date";
                continue;
            }
            $departure = $row['d'];
            if ($pushDeparture && $departure !== null && $departure < $pushed) {
                $departure = $pushed;
            }
            $fixed[] = [
                'pitch'     => (int) $row['Piazzola'],
                'arrival'   => $row['a'],
                'departure' => $departure,
                'power'     => isPowerVehicle($row['Corrente']),
                // The vehicle's length, for the street-order rule (null when the table has none).
                'effective' => $row['Lunghezza'] === null ? null : effectiveLengthTenths((float) $row['Lunghezza']),
            ];
            $warning = engineFitWarning("{$table} {$row['code']}", $row['Lunghezza'] === null ? null : (float) $row['Lunghezza'], (int) $row['Piazzola']);
            if ($warning !== null) {
                $warnings[] = $warning;
            }
        }
    }

    // ── What the engine itself assigned earlier ───────────────
    $auto      = [];
    $autoTable = true;
    try {
        foreach ($pdo->query('SELECT registration_code, piazzola FROM auto_assignments')->fetchAll() as $row) {
            $auto[$row['registration_code']] = (int) $row['piazzola'];
        }
    } catch (PDOException $e) {
        $autoTable = false;   // table not created yet: every set pitch counts as human-set
    }

    // ── Reservations ──────────────────────────────────────────
    $movable = [];
    $rows    = [];
    $reservations = $pdo->query(
        "SELECT id_prenotazione AS id, `Registration Code` AS code, Name, Lunghezza, Corrente,
                Piazzola, `Arrival DateTime` AS a, `Departure DateTime` AS d, `Timestamp` AS booked,
                `Pitch Locked` AS locked
           FROM prenotazioni
          WHERE Active = 'Y'"
    )->fetchAll();

    foreach ($reservations as $row) {
        $label = "prenotazioni {$row['code']}";
        if ($row['a'] === null || $row['d'] === null) {
            $skipped[] = "{$label}: arrival or departure missing";
            continue;
        }
        if ($row['d'] <= $row['a']) {
            $skipped[] = "{$label}: departure not after arrival";
            continue;
        }
        if ($row['d'] <= $pushed) {
            $skipped[] = "{$label}: stale (departure passed or within minutes)";
            continue;
        }

        $current = $row['Piazzola'] === null ? null : (int) $row['Piazzola'];

        // Policy (manager's rule): ONLY reservations in `prenotazioni` can be moved to reach the
        // best allocation, and by default ALL of them can, whoever set their pitch. Guests in
        // registrati, stanziali and rimessaggi are physically on site and never move (above).
        // Exception: staff LOCKED the reservation on its pitch (checkbox "Non spostare da questa piazzola", column `Pitch Locked`).
        // A locked reservation is treated like a guest on site: it enters $fixed and the allocator plans the others
        // around it. The lock needs a pitch; the forms never save one without it, but rows written elsewhere could.
        // Legacy mode --keep-manual: a pitch the engine did not write itself stays fixed.
        // A frozen pitch (dated, "until removed" or weekly) never holds a reservation: it is EMPTIED. The freeze is
        // already in $fixed as a closed window, so a reservation sitting on that pitch in that period is simply
        // movable like any other and the allocator relocates it (or leaves it without a pitch if nothing fits).
        // A LOCKED reservation on a frozen pitch is not moved: the lock wins and the clash is reported (see below).
        $arrival = $row['a'] < $nowStr ? $pushed : $row['a'];

        $wantsLock = ($row['locked'] ?? 'N') === 'Y';
        if ($wantsLock && $current === null) {
            $warnings[] = "{$label}: locked but has no pitch, the lock is ignored";
        }
        $isLocked  = $wantsLock && $current !== null;
        $isMovable = !$isLocked
            && ($current === null || !$keepManual || ($auto[$row['code']] ?? null) === $current);

        if (!$isMovable) {
            $stay = [
                'pitch'     => $current,
                'arrival'   => $arrival,
                'departure' => $row['d'],
                'power'     => isPowerVehicle($row['Corrente']),
                'effective' => $row['Lunghezza'] === null ? null : effectiveLengthTenths((float) $row['Lunghezza']),
            ];
            $fixed[] = $stay;
            if ($isLocked) {
                $lockedStays[] = ['label' => $label, 'index' => array_key_last($fixed)];
            }
            $fixedReservations[] = ['code' => $row['code'], 'name' => $row['Name'], 'pitch' => $current,
                                    'why' => $isLocked ? 'locked by staff' : 'set by hand'];
            $warning = engineFitWarning($label, $row['Lunghezza'] === null ? null : (float) $row['Lunghezza'], $current);
            if ($warning !== null) {
                $warnings[] = $warning;
            }
            continue;
        }

        $id = (int) $row['id'];
        $movable[] = [
            'id'        => $id,
            'group'     => $row['Name'] . '|' . $row['a'] . '|' . $row['d'],
            // Not yet arrived but the arrival time has passed: the stay starts "now", as mappa.php does.
            'arrival'   => $arrival,
            'departure' => $row['d'],
            'booked'    => $row['booked'] ?? '0000-00-00',
            'effective' => effectiveLengthTenths($row['Lunghezza'] === null ? null : (float) $row['Lunghezza']),
            'power'     => isPowerVehicle($row['Corrente']),
            'current'   => $current,   // kept unless it is no longer valid or a move improves the allocation
        ];
        $rows[$id] = $row + ['current' => $current];
    }

    // ── Locked reservations that clash with another fixed stay ──
    // A lock is an order from staff, so the engine never resolves a clash by moving the locked reservation. It cannot
    // move a guest on site or open a frozen pitch either. All it can do is say so, and staff decide.
    foreach (engineLockClashes($fixed, $lockedStays) as $clash) {
        $warnings[] = $clash;
    }

    return ['movable' => $movable, 'fixed' => $fixed, 'skipped' => $skipped, 'warnings' => $warnings, 'fixedReservations' => $fixedReservations, 'rows' => $rows, 'autoTable' => $autoTable, 'freezes' => $activeFreezes];
}

/**
 * Ask the allocator for a pitch for every movable reservation.
 *
 * @param bool $stable true (default): a reservation keeps its current pitch unless that pitch is
 *        no longer valid or a move improves the allocation. false: ignore current pitches and
 *        recompute everything from scratch (many more moves; for comparison only).
 * @param int|null $inversions Set to the number of street-order inversions left (a longer vehicle nearer the street
 *        than a shorter one, same column of 9 m pitches, on site together) that could not be removed.
 *
 * @return array<int, array{pitch: ?int, reason: string}>
 */
function engineDecide(array $loaded, bool $stable = true, ?int &$inversions = null): array
{
    $allocator = new PitchAllocator($loaded['fixed'], 3, null, 20, $stable);
    $decisions = $allocator->allocate($loaded['movable']);
    $inversions = $allocator->streetInversions();

    return $decisions;
}

/**
 * Independent safety check of a set of decisions: no two stays may overlap
 * on one pitch, and no pitch may be an ineligible one. Written
 * separately from the allocator on purpose: if the allocator has a bug, this
 * check must not share it. Write mode (Step 3) must refuse to save when this
 * returns anything.
 *
 * @return string[] Problems found; empty = decisions are consistent.
 */
function engineVerify(array $loaded, array $decisions): array
{
    $problems = [];
    $byPitch  = [];

    foreach ($loaded['fixed'] as $stay) {
        $byPitch[$stay['pitch']][] = ['fixed', $stay['arrival'], $stay['departure']];
    }
    foreach ($loaded['movable'] as $r) {
        $pitch = $decisions[$r['id']]['pitch'] ?? null;
        if ($pitch === null) {
            continue;
        }
        if (!pitchIsEligible($r['effective'] ?? 0, $r['power'], $pitch, true)) {   // true: the 9 m exception for 7.2/7.4 m is a valid decision
            $problems[] = "reservation {$r['id']} on ineligible pitch {$pitch}";
        }
        $byPitch[$pitch][] = ["reservation {$r['id']}", $r['arrival'], $r['departure']];
    }

    foreach ($byPitch as $pitch => $stays) {
        for ($i = 0, $n = count($stays); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ($stays[$i][0] === 'fixed' && $stays[$j][0] === 'fixed') {
                    continue;   // two fixed stays overlapping is the staff's data, not the engine's output
                }
                if (stayIntervalsOverlap($stays[$i][1], $stays[$i][2], $stays[$j][1], $stays[$j][2])) {
                    $problems[] = "pitch {$pitch}: {$stays[$i][0]} overlaps {$stays[$j][0]}";
                }
            }
        }
    }

    return $problems;
}

/**
 * Explain one decision: every pitch the reservation was eligible for, best
 * score first, with who holds that pitch in the FINAL allocation.
 *
 * Use it to answer "why did it choose pitch X and not Y?": a better-scoring
 * pitch that is listed as held is the reason it was skipped.
 *
 * @return array|null null when $id is not a movable reservation.
 */
function engineExplain(array $loaded, array $decisions, int|string $id): ?array
{
    $target = null;
    foreach ($loaded['movable'] as $r) {
        if ($r['id'] === $id) {
            $target = $r;
        }
    }
    if ($target === null) {
        return null;
    }

    $eligible = $target['effective'] === null ? [] : eligiblePitches($target['effective'], $target['power'], true);

    // Pitches of group mates (same group, other reservations), as the allocator sees them.
    $groupPitches = [];
    foreach ($loaded['movable'] as $r) {
        if ($r['id'] !== $id && $r['group'] === $target['group'] && ($decisions[$r['id']]['pitch'] ?? null) !== null) {
            $groupPitches[] = $decisions[$r['id']]['pitch'];
        }
    }

    $rows = [];
    foreach ($eligible as $pitch) {
        $holder = null;
        foreach ($loaded['fixed'] as $stay) {
            if ($stay['pitch'] === $pitch
                && stayIntervalsOverlap($target['arrival'], $target['departure'], $stay['arrival'], $stay['departure'])) {
                $holder = 'fixed stay until ' . ($stay['departure'] ?? 'open end');
                break;
            }
        }
        if ($holder === null) {
            foreach ($loaded['movable'] as $r) {
                if ($r['id'] !== $id && ($decisions[$r['id']]['pitch'] ?? null) === $pitch
                    && stayIntervalsOverlap($target['arrival'], $target['departure'], $r['arrival'], $r['departure'])) {
                    $holder = "reservation {$r['id']}";
                    break;
                }
            }
        }
        $rows[] = [
            'pitch'  => $pitch,
            'score'  => pitchScore($target['effective'], $target['power'], $pitch, $groupPitches, false),
            'holder' => $holder,
        ];
    }
    usort($rows, fn ($a, $b) => compareScores($a['score'], $b['score']));

    return ['reservation' => $target, 'chosen' => $decisions[$id]['pitch'] ?? null, 'rows' => $rows];
}

/** Bookkeeping table: which pitch the engine wrote for which reservation. */
const ENGINE_AUTO_TABLE_DDL = "CREATE TABLE IF NOT EXISTS `auto_assignments` (
  `registration_code` VARCHAR(50)      NOT NULL,
  `piazzola`          TINYINT UNSIGNED NOT NULL,
  `assigned_at`       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`registration_code`)
)";

/**
 * Create a table only when it is missing.
 *
 * Why not just run "CREATE TABLE IF NOT EXISTS" every time: MySQL checks the CREATE privilege
 * BEFORE it looks at whether the table exists. A production database user restricted to what the
 * engine needs (README, security item S11) has no CREATE, so the statement would fail on every run
 * even though the table is there. Asking information_schema first means the DDL runs only once,
 * and a restricted user works as long as someone created the tables by hand
 * (the SQL is in schema.sql).
 */
function engineEnsureTable(PDO $pdo, string $table, string $ddl): void
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t');
    $stmt->execute(['t' => $table]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec($ddl);
    }
}

/**
 * The run lock. A MySQL "advisory lock" is a named flag held by one database connection:
 * GET_LOCK(name, 0) returns 1 if we got it, 0 if another connection holds it (0 = do not wait).
 * MySQL frees it by itself when the connection closes, even if the PHP process crashes, which a
 * lock FILE could not do (it would stay behind and block every later run).
 */
const ENGINE_LOCK_NAME = 'auto_assign';

function engineLockAcquire(PDO $pdo): bool
{
    return (int) $pdo->query("SELECT GET_LOCK('" . ENGINE_LOCK_NAME . "', 0)")->fetchColumn() === 1;
}

function engineLockRelease(PDO $pdo): void
{
    $pdo->query("SELECT RELEASE_LOCK('" . ENGINE_LOCK_NAME . "')")->fetchColumn();
}

/**
 * Refuse to continue unless the connection points at a local dev database.
 * The same two checks as dev/seed.php: a wrong db.env must never be able to
 * make a test run write to production.
 *
 * @param array $env The parsed db.env (DB_HOST, DB_NAME, ...).
 */
function engineAssertDevDatabase(array $env): void
{
    if (!in_array($env['DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true)
        || !str_ends_with($env['DB_NAME'] ?? '', '_dev')) {
        fwrite(STDERR, "Refusing: --write and --undo work only on a local database whose name ends with _dev.\n");
        exit(3);
    }
}

/**
 * Save the decisions into prenotazioni.Piazzola, inside one transaction.
 *
 * Safety measures, each one on purpose:
 *   • a MySQL advisory lock, so two runs never write at the same time;
 *   • the UPDATE only matches if Piazzola still has the value the engine read
 *     (`<=>` is NULL-safe equality). If staff changed it in the meantime the
 *     row is skipped, never overwritten;
 *   • one transaction: either every change is saved or none;
 *   • every pitch written is recorded in auto_assignments, so the next run
 *     knows which pitches are its own.
 *
 * @param bool $markMoved TEST ONLY. Overwrites the licence plate (`Plate`) of every reservation
 *        whose pitch CHANGED from one pitch to another with "Moved from <old pitch>", so that
 *        moves are easy to spot on the map and show where each came from. The original plate is lost. It must never be on in production:
 *        the default is false and the only caller that passes true is the dev-only command line
 *        runner below.
 *
 * @param bool $lockHeld true when the caller (engineRun) already holds the run lock because it took
 *        it BEFORE reading, so the data read and the data written belong to the same moment. false:
 *        take the lock here, for a caller that only writes.
 *
 * @return array{written: int, cleared: int, unchanged: int, skipped: int, marked: int}
 */
function engineWrite(PDO $pdo, array $loaded, array $decisions, bool $markMoved = false, bool $lockHeld = false): array
{
    engineEnsureTable($pdo, 'auto_assignments', ENGINE_AUTO_TABLE_DDL);   // DDL commits implicitly: do it before the transaction

    if (!$lockHeld && !engineLockAcquire($pdo)) {
        throw new RuntimeException('Another run is active (lock ' . ENGINE_LOCK_NAME . ' is held).');
    }

    $result = ['written' => 0, 'cleared' => 0, 'unchanged' => 0, 'skipped' => 0, 'marked' => 0];
    try {
        $pdo->beginTransaction();

        // Forget bookkeeping that no longer matches reality (row gone, inactive,
        // or the pitch was edited by staff).
        $pdo->exec(
            "DELETE a FROM auto_assignments a
               LEFT JOIN prenotazioni p ON p.`Registration Code` = a.registration_code
              WHERE p.id_prenotazione IS NULL OR p.Active <> 'Y'
                 OR p.Piazzola IS NULL OR p.Piazzola <> a.piazzola"
        );

        $update = $pdo->prepare(
            "UPDATE prenotazioni SET Piazzola = :new
              WHERE id_prenotazione = :id AND Active = 'Y' AND Piazzola <=> :old"
        );
        $remember = $pdo->prepare(
            "INSERT INTO auto_assignments (registration_code, piazzola) VALUES (:code, :pitch)
             ON DUPLICATE KEY UPDATE piazzola = VALUES(piazzola), assigned_at = NOW()"
        );
        $forget = $pdo->prepare('DELETE FROM auto_assignments WHERE registration_code = :code');
        $mark   = $pdo->prepare('UPDATE prenotazioni SET Plate = :plate WHERE id_prenotazione = :id');

        foreach ($loaded['movable'] as $r) {
            $row = $loaded['rows'][$r['id']];
            $old = $row['current'];
            $new = $decisions[$r['id']]['pitch'];

            if ($new === $old) {
                $new === null ? $forget->execute(['code' => $row['code']])
                              : $remember->execute(['code' => $row['code'], 'pitch' => $new]);
                $result['unchanged']++;
                continue;
            }

            $update->execute(['new' => $new, 'id' => $r['id'], 'old' => $old]);
            if ($update->rowCount() !== 1) {
                $result['skipped']++;   // changed by someone else since we read it
                continue;
            }

            if ($new === null) {
                $forget->execute(['code' => $row['code']]);
                $result['cleared']++;
            } else {
                $remember->execute(['code' => $row['code'], 'pitch' => $new]);
                $result['written']++;
                if ($markMoved && $old !== null) {   // had a pitch before and got a different one
                    $mark->execute(['id' => $r['id'], 'plate' => "Moved from {$old}"]);
                    $result['marked']++;
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        if (!$lockHeld) {
            engineLockRelease($pdo);   // a lock taken by the caller is released by the caller
        }
    }

    return $result;
}

/**
 * Remove every pitch the engine wrote: set Piazzola back to NULL where it
 * still equals the recorded value, then empty the bookkeeping table.
 *
 * @return int Number of reservations cleared.
 */
function engineUndo(PDO $pdo): int
{
    engineEnsureTable($pdo, 'auto_assignments', ENGINE_AUTO_TABLE_DDL);
    $pdo->beginTransaction();
    try {
        $count = $pdo->exec(
            "UPDATE prenotazioni p
               JOIN auto_assignments a ON a.registration_code = p.`Registration Code` AND a.piazzola = p.Piazzola
                SET p.Piazzola = NULL"
        );
        $pdo->exec('DELETE FROM auto_assignments');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return (int) $count;
}

/**
 * Stages 3-4: which dates and lengths must the public form stop offering, given the final allocation?
 *
 * Call it right after the decisions are final (the command-line runner does; the future trigger of
 * Step 4 must do the same). Every pitch in use counts: guests on site, frozen pitches (the "fixed" stays)
 * and every reservation that received a pitch. A reservation left without a pitch occupies nothing.
 *
 * It computes the whole "auto" section from scratch on every run. Because the section is replaced as a
 * whole, a block disappears by itself when a cancellation or a move frees the pitches, and the hand-made
 * blocks of bUI.php (the top-level keys of config2.json) are never read for writing, so they can never
 * be removed from here.
 *
 * @param bool $write false = only compute (dry run). true = also save into config2.json, on every call:
 *        even when the blocks are identical to the saved ones the file is saved, because the "updatedAt" it
 *        carries is the time of the last completed run. "changed" in the result still says whether the blocks differ.
 *
 * @return array{auto: array, previous: array, written: bool, changed: bool, receptionStart: ?string, receptionEnd: ?string,
 *         movedForward: array<string, array{from: array, to: array}>} movedForward: the manager's ranges replaced (date => before / after)
 * @throws ConfigStoreException when config2.json is unreadable (the allocation is already final: report and stop)
 */
function engineAvailability(array $loaded, array $decisions, DateTimeImmutable $now, string $configPath, bool $write): array
{
    // Guests on site and reservations that got a pitch are stays. Frozen pitches are NOT: they are closed windows,
    // converted below once the reception hours are known (a night is busy when no guest could sleep it).
    $stays   = [];
    $windows = [];
    foreach ($loaded['fixed'] as $stay) {
        empty($stay['frozen']) ? $stays[] = $stay : $windows[] = $stay;
    }
    foreach ($loaded['movable'] as $r) {
        $pitch = $decisions[$r['id']]['pitch'] ?? null;
        if ($pitch !== null) {
            $stays[] = ['pitch' => $pitch, 'arrival' => $r['arrival'], 'departure' => $r['departure']];
        }
    }

    // The reception hours are hand-made values, read only. The closing time decides the night window of the
    // entries; opening and closing together decide the arrival windows (from which hour a length may arrive).
    $file           = configRead($configPath);
    $reception      = is_array($file['globalAvailability'] ?? null) ? $file['globalAvailability'] : [];
    $receptionEnd   = is_string($reception['end'] ?? null) ? $reception['end'] : null;
    $receptionStart = is_string($reception['start'] ?? null) ? $reception['start'] : null;
    $previous       = is_array($file['auto'] ?? null) ? $file['auto'] : [];

    // The manager's own blocks are read. The engine skips automatic entries the manager already has (or has deleted from the
    // automatic list, autoDismissed). The one thing it may do to the manager's settings: when guests extend their stay and the
    // space comes later than the manager allowed, it moves the manager's arrival range FORWARD, i.e. removes the manager's range for that date and
    // writes the stricter one into "auto" (with a record of the manager's original, so it never goes earlier than that).
    $manual = array_diff_key($file, ['auto' => 1]);
    $floors = is_array($previous['arrivalFloors'] ?? null) ? $previous['arrivalFloors'] : [];

    // Frozen windows count as busy even with no vehicle on the pitch (see availabilityWindowStays).
    $stays = array_merge($stays, availabilityWindowStays($windows, $receptionStart, $receptionEnd));

    // Pitches closed for good (the manager's permanent freezes, for instance 45-49) are not capacity: left out of the pools.
    $closed = availabilityClosedPitches($windows, $now->format('Y-m-d'));

    $auto = availabilityFromStays($stays, $now->format('Y-m-d'), $receptionEnd, AVAILABILITY_HORIZON_NIGHTS, AVAILABILITY_NIGHT_ONLY, $receptionStart, $manual, $floors, $closed);

    // Dates whose hand-made range the engine replaces now: the manager has a range there AND the record of it is in the new "auto".
    $handRanges = is_array($manual['arrivalTimeRestrictions'] ?? null) ? $manual['arrivalTimeRestrictions'] : [];
    $takeOver   = array_values(array_intersect(array_keys($auto['arrivalFloors'] ?? []), array_keys($handRanges)));
    $movedForward = [];
    foreach ($takeOver as $date) {
        $movedForward[$date] = ['from' => $handRanges[$date], 'to' => $auto['arrivalTimeRestrictions'][$date]];
    }

    // "changed" compares the blocks WITHOUT the timestamp: it answers "did the result differ from the saved one?"
    // and is only reported (CLI text, audit log). It no longer decides whether the file is saved.
    $strip   = static fn (array $a): array => array_diff_key($a, ['updatedAt' => 1]);
    $changed = $strip($previous) !== $strip($auto) || $takeOver !== [];
    $auto = ['updatedAt' => $now->format('Y-m-d H:i:s')] + $auto;   // timestamp first, for whoever opens the file

    // updatedAt means "the engine last finished a run", not "the engine last changed something", so a live run
    // saves even when nothing changed: the manager sees on bUI.php that the engine is alive. A run that stops early
    // (busy, failed checks, unreadable config) never reaches this point, so the stamp does not advance on those.
    $written = false;
    if ($write) {
        configSaveAuto($configPath, $auto, $takeOver);
        $written = true;
    }

    return ['auto' => $auto, 'previous' => $previous, 'written' => $written, 'receptionStart' => $receptionStart, 'receptionEnd' => $receptionEnd,
            'changed' => $changed, 'movedForward' => $movedForward];
}

/**
 * One complete engine run: read, decide, verify, save, update config2.json.
 *
 * This is THE entry point of the engine. The command line (below) and the web endpoint that the
 * Apps Script timer calls (main/api/auto_assign.php) both call it, so the two can never drift apart.
 * It prints nothing and never calls exit(): the caller decides how to report the result.
 *
 * Order of the stages, and why:
 *   1. Load the frozen pitches. A broken file throws PitchFreezeException BEFORE anything else: carrying
 *      on without the freezes could move clients the manager froze (fail closed).
 *   2. Take the run lock (only when writing) BEFORE reading the database. If the lock were taken only at
 *      the moment of writing, two overlapping runs could both read the same old data and each write a
 *      different "best" answer. With the lock first, a second run finds it taken and stops at once.
 *   3. Read, decide, verify. A failed verification returns the problems and saves NOTHING.
 *   4. Save the pitches (one transaction), then update config2.json. The availability stage is last and
 *      its failure is reported, not thrown: the pitches are already final and saved.
 *
 * @param array $options
 *        write       bool  save pitches (and, unless writeConfig is false, config2.json). Default false = dry run.
 *        writeConfig bool  save config2.json. Default: same as write. Pitches saved but config2.json untouched = false.
 *        keepManual  bool  legacy protection, see engineLoad().
 *        stable      bool  keep a valid current pitch (default true).
 *        markMoved   bool  TEST ONLY (dev database): rewrite the plate of moved reservations. Never true in production.
 *
 * @return array{busy: bool, loaded: ?array, decisions: array, problems: string[], saved: ?array,
 *               availability: ?array, availabilityError: ?string, configPath: ?string, streetInversions: int}
 *         busy: another run holds the lock, nothing was done.
 * @throws PitchFreezeException when pitch_freezes.json exists but is unreadable.
 */
function engineRun(PDO $pdo, DateTimeImmutable $now, array $options = []): array
{
    $write       = (bool) ($options['write'] ?? false);
    $writeConfig = $write && (bool) ($options['writeConfig'] ?? true);

    $result = ['busy' => false, 'loaded' => null, 'decisions' => [], 'problems' => [], 'saved' => null,
               'availability' => null, 'availabilityError' => null, 'configPath' => null, 'streetInversions' => 0];

    $freezes = pitchFreezeLoad(pitchFreezePath());

    if ($write && !engineLockAcquire($pdo)) {
        $result['busy'] = true;

        return $result;
    }

    try {
        $loaded    = engineLoad($pdo, $now, (bool) ($options['keepManual'] ?? false), $freezes);
        $decisions = engineDecide($loaded, (bool) ($options['stable'] ?? true), $inversions);
        $problems  = engineVerify($loaded, $decisions);

        $result['loaded']           = $loaded;
        $result['decisions']        = $decisions;
        $result['streetInversions'] = (int) $inversions;
        $result['problems']  = $problems;
        if ($problems !== []) {
            return $result;
        }

        if ($write) {
            $result['saved'] = engineWrite($pdo, $loaded, $decisions, (bool) ($options['markMoved'] ?? false), true);
        }

        try {
            $result['configPath']   = configStorePath();
            $result['availability'] = engineAvailability($loaded, $decisions, $now, $result['configPath'], $writeConfig);
        } catch (ConfigStoreException $e) {
            $result['availabilityError'] = $e->getMessage();
        }
    } finally {
        if ($write) {
            engineLockRelease($pdo);
        }
    }

    return $result;
}

// ============================================================
//  Command-line runner. Only runs when this file is executed directly,
//  not when another file (a test) includes it.
// ============================================================
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    date_default_timezone_set('Europe/Rome');

    $options = getopt('', ['now::', 'only-open', 'changes-only', 'explain:', 'write', 'undo', 'show-fixed', 'keep-manual', 'from-scratch']);
    $now     = new DateTimeImmutable($options['now'] ?? 'now');

    // Same root rule as bootstrap.php, so the dev override works here too.
    define('GESTIONALE_ROOT', getenv('GESTIONALE_ROOT') ?: dirname(__DIR__, 4));
    require __DIR__ . '/db.php';   // defines $pdo (exits with an error if db.env is missing)

    $writing = isset($options['write']) || isset($options['undo']);
    if ($writing) {
        engineAssertDevDatabase($env);   // $env was parsed by db.php
    } else {
        // Belt and braces: the dry run must not be able to change anything, even by mistake.
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    }

    if (isset($options['undo'])) {
        printf("Undo: %d reservation(s) set back to no pitch.\n", engineUndo($pdo));
        exit(0);
    }

    // The whole run (read, decide, verify, save, availability) happens inside engineRun(); the rest of
    // this file only PRINTS what it returned. A broken pitch_freezes.json stops the run before anything is
    // read or written (fail closed): carrying on without it could move clients the manager froze.
    $keepManual = isset($options['keep-manual']);
    try {
        $run = engineRun($pdo, $now, [
            'write'      => isset($options['write']),
            'keepManual' => $keepManual,
            'stable'     => !isset($options['from-scratch']),
            // TEST ONLY: engineAssertDevDatabase() above guarantees this is a local *_dev database, so
            // reallocated reservations get the plate "Moved from <old pitch>". The production runner (the web
            // endpoint) never passes this.
            'markMoved'  => true,
        ]);
    } catch (PitchFreezeException $e) {
        fwrite(STDERR, 'Refusing to run: ' . $e->getMessage() . "\nFix or remove the file, then run again. Nothing was changed.\n");
        exit(2);
    }
    if ($run['busy']) {
        fwrite(STDERR, 'Another run is active (lock ' . ENGINE_LOCK_NAME . " is held). Nothing was changed.\n");
        exit(4);
    }
    $loaded    = $run['loaded'];
    $decisions = $run['decisions'];

    printf("%s at %s.\n", isset($options['write']) ? 'WRITE run (dev database)' : 'Dry run. Nothing is written', $now->format('Y-m-d H:i'));
    printf("Fixed stays: %d. Movable reservations: %d.\n", count($loaded['fixed']), count($loaded['movable']));
    foreach ($loaded['freezes'] as $f) {
        printf("Frozen pitch %d from %s %s%s\n", $f['pitch'], $f['from'], $f['to'] === null ? 'until removed' : 'to ' . $f['to'],
            $f['note'] === '' ? '' : " ({$f['note']})");
    }
    if ($loaded['fixedReservations'] !== []) {
        printf("Reservations the engine will not touch: %d%s\n", count($loaded['fixedReservations']),
            isset($options['show-fixed']) ? '' : ' (add --show-fixed to list them)');
    }
    if (isset($options['show-fixed'])) {
        foreach ($loaded['fixedReservations'] as $f) {
            printf("  %-12s %-18s pitch %-3d %s\n", $f['code'], substr($f['name'], 0, 18), $f['pitch'], $f['why']);
        }
    }
    if ($keepManual) {
        echo "KEEP-MANUAL mode: a pitch the engine did not write itself is treated as a human choice and left unchanged.\n";
    }
    if (!$loaded['autoTable']) {
        echo "Note: table auto_assignments does not exist: every pitch already set counts as human-set.\n";
    }
    foreach ($loaded['skipped'] as $line) {
        echo "Skipped: {$line}\n";
    }
    if ($loaded['warnings'] !== []) {
        echo "Warnings (the engine leaves these as they are; staff decide):\n";
        foreach ($loaded['warnings'] as $line) {
            echo "  {$line}\n";
        }
    }
    echo PHP_EOL;

    printf("%-6s %-14s %-16s %-16s %3s %5s %5s %3s %7s %7s %-6s %s\n",
        'id', 'code', 'name', 'arrival', 'n', 'len', 'eff', 'A', 'current', 'new', 'change', 'reason');

    $assigned = $unassigned = $changed = 0;
    foreach ($loaded['movable'] as $r) {
        $d   = $decisions[$r['id']];
        $row = $loaded['rows'][$r['id']];
        $new = $d['pitch'];
        $new === null ? $unassigned++ : $assigned++;
        if ($new !== $row['current']) {
            $changed++;
        }
        // change: NEW = had no pitch and gets one; MOVED = had a pitch and gets another.
        $change = $row['current'] === null ? ($new === null ? '' : 'NEW') : ($new !== $row['current'] ? 'MOVED' : '');
        if (isset($options['only-open']) && $new !== null) {
            continue;
        }
        if (isset($options['changes-only']) && $change === '') {
            continue;
        }
        printf("%-6d %-14s %-16s %-16s %3d %5s %5s %3s %7s %7s %-6s %s\n",
            $r['id'],
            substr($row['code'], 0, 14),
            substr($row['Name'], 0, 16),
            substr($row['a'], 0, 16),
            stayNights($row['a'], $row['d']),
            $row['Lunghezza'] ?? '-',
            $r['effective'] === null ? '-' : number_format($r['effective'] / 10, 1),
            $r['power'] ? 'P' : '',
            $row['current'] ?? '-',
            $new ?? '-',
            $change,
            $d['reason']
        );
    }

    printf("\nAssigned: %d. Without a pitch: %d. Different from the current pitch: %d.\n", $assigned, $unassigned, $changed);
    if ($run['streetInversions'] > 0) {
        printf("Street order: %d pair(s) where a longer vehicle sits nearer the street than a shorter one in the same column (no valid swap exists).\n", $run['streetInversions']);
    }

    if (isset($options['explain'])) {
        $explained = engineExplain($loaded, $decisions, (int) $options['explain']);
        if ($explained === null) {
            echo "\nNo movable reservation with id {$options['explain']}.\n";
        } else {
            $r = $explained['reservation'];
            printf("\nExplanation for reservation %d (effective %.1f m, %s, %d night(s)):\n",
                $r['id'], ($r['effective'] ?? 0) / 10, $r['power'] ? 'power vehicle' : 'not a power vehicle',
                stayNights($r['arrival'], $r['departure']));
            echo "Score = [power tier, group distance, levels up, slack, street rank, pitch]; smaller wins, left to right.\n";
            printf("%-6s %-5s %-4s %-24s %s\n", 'pitch', 'len', 'pwr', 'score', 'status in the final allocation');
            foreach ($explained['rows'] as $row) {
                $info = pitchInventory()[$row['pitch']];
                printf("%-6d %-5.1f %-4s %-24s %s%s\n",
                    $row['pitch'], $info['length'] / 10, $info['power'] ? '*' : '',
                    '[' . implode(',', $row['score']) . ']',
                    $row['holder'] === null ? 'free' : 'held by ' . $row['holder'],
                    $row['pitch'] === $explained['chosen'] ? '   <-- chosen' : '');
            }
        }
    }

    $problems = $run['problems'];
    echo $problems === [] ? "Integrity check: OK (no overlaps, all pitches eligible).\n" : "Integrity check FAILED:\n  " . implode("\n  ", $problems) . "\n";
    if ($problems !== []) {
        exit(1);
    }

    if ($run['saved'] !== null) {
        $w = $run['saved'];
        printf("Saved: %d pitch(es) written, %d cleared, %d unchanged, %d skipped (changed meanwhile).\n",
            $w['written'], $w['cleared'], $w['unchanged'], $w['skipped']);
        printf("Test marking: %d reservation(s) moved to a different pitch now show the plate \"Moved from <old pitch>\".\n", $w['marked']);
    }

    // Stages 3-4 ran last, on the final decisions. A problem there is reported but does not undo the allocation.
    if ($run['availabilityError'] !== null) {
        fwrite(STDERR, "\nAvailability stage failed: " . $run['availabilityError'] . "\nThe pitches above are final; config2.json was not changed.\n");
        exit(2);
    }
    $a          = $run['availability'];
    $configPath = $run['configPath'];

    echo "\nAvailability (blocks for the public form)\n";
    echo AVAILABILITY_NIGHT_ONLY
        ? "Entries block only the nights slept (a guest departing that day stays possible).\n"
        : "Entries block the whole day: no vehicle of a blocked length can book a stay touching it.\n";
    $dates = $a['auto']['arrivalDisabledDates'];
    printf("Dates with no pitch left for any length: %d%s\n", count($dates), $dates === [] ? '' : ' (' . implode(', ', array_slice($dates, 0, 12)) . (count($dates) > 12 ? ', ...' : '') . ')');
    $groups = [];   // "start -> end" or "start -> end (from-until)" => lengths; a timed rule blocks only that part of the day
    foreach ($a['auto']['lengthRestrictions'] as $rule) {
        $window = isset($rule['startTime']) ? " ({$rule['startTime']}-{$rule['endTime']})" : '';
        $groups["{$rule['startDate']} -> {$rule['endDate']}{$window}"][] = $rule['length'];
    }
    printf("Length blocks: %d period(s), %d entr%s.\n", count($groups), count($a['auto']['lengthRestrictions']), count($a['auto']['lengthRestrictions']) === 1 ? 'y' : 'ies');
    foreach ($groups as $period => $lengths) {
        printf("  %-38s %s m\n", $period, implode(' ', $lengths));
    }
    $ranges = $a['auto']['arrivalTimeRestrictions'] ?? [];
    $fmt = fn (array $list): string => implode(', ', array_map(fn (array $r): string => "{$r['start']}-{$r['end']}", $list));
    if ($a['receptionStart'] === null || $a['receptionEnd'] === null) {
        echo "Arrival hours: off (globalAvailability start/end missing in config2.json).\n";
    } else {
        printf("Arrival hours limited (reception %s-%s): %d day(s), the same for every length (lengths that open later have their own timed block above).\n", $a['receptionStart'], $a['receptionEnd'], count($ranges));
        foreach ($ranges as $date => $list) {
            printf("  %-12s arrivals %s\n", $date, $fmt($list));
        }
        foreach ($a['movedForward'] as $date => $move) {
            printf("  %-12s MOVED FORWARD: your range %s %s, now automatic: %s\n", $date, $fmt($move['from']),
                $a['written'] ? 'was removed' : 'would be removed', $fmt($move['to']));
        }
    }
    // Until what time a stay of a length may LEAVE on a date (auto.departureLimits): one line per date and time, with the lengths.
    $limits = [];
    foreach ($a['auto']['departureLimits'] ?? [] as $limit) {
        $limits["{$limit['date']}  leave by {$limit['latest']}"][] = $limit['length'];
    }
    printf("Departure limits: %d entr%s.\n", count($a['auto']['departureLimits'] ?? []), count($a['auto']['departureLimits'] ?? []) === 1 ? 'y' : 'ies');
    foreach ($limits as $what => $lengths) {
        printf("  %-30s %s m\n", $what, implode(' ', $lengths));
    }
    if (!$a['changed']) {
        echo "No change from the automatic blocks already in config2.json."
            . ($a['written'] ? " Only the run time (updatedAt) was refreshed.\n" : "\n");
    } elseif ($a['written']) {
        echo "Saved into the \"auto\" section of {$configPath}. "
            . ($a['movedForward'] === [] ? "Hand-made blocks untouched.\n" : "Hand-made blocks untouched, except the arrival range(s) moved forward above.\n");
    } else {
        echo "Dry run: config2.json not written. It would change.\n";
    }
    exit(0);
}
