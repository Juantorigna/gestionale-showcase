<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';
require dirname(__DIR__, 2) . '/app/includes/db.php';
require dirname(__DIR__, 2) . '/app/includes/pitch_freeze.php';

// ============================================================
//  Action dispatcher: frozen pitches (sidebar of the map)
//
//  The sidebar JS (mappa_freeze.js) POSTs to this same page with
//  form_action = freeze_add | freeze_remove | engine_run. Same pattern as the other
//  pages: check CSRF, then require the action file, which answers with
//  JSON and calls exit(). It runs BEFORE the UPDATE statements below,
//  so saving a freeze does not touch the reservation tables.
//  engine_run (mappa_engine.js, the "Alloca piazzole" button) runs the engine one extra time, now.
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_action'])) {
    header('Content-Type: application/json; charset=utf-8');

    $freezeActions = [
        'freeze_add'    => 'freeze_pitch.php',
        'freeze_remove' => 'unfreeze_pitch.php',
        'engine_run'    => 'run_engine.php',
    ];
    $action = (string)$_POST['form_action'];

    if (!isset($freezeActions[$action])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Azione non valida.'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // hash_equals compares in constant time, so response timing reveals nothing about the token.
    if (empty($_SESSION['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        error_log("[mappa.php] CSRF mismatch ({$action}).");
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Token CSRF non valido.'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    require dirname(__DIR__, 2) . '/app/actions/' . $freezeActions[$action];
    exit();   // the action files exit() themselves; this is a safety net
}


// ── Helper ────────────────────────────────────────────────
/**
 * Format a nullable MySQL DATETIME string to Italian dd/mm/yyyy HH:MM.
 * Returns '' if the value is NULL, empty, or unparseable.
 */
function fmtDt(?string $dt): string {
    if ($dt === null || $dt === '') return '';
    $ts = strtotime($dt);
    return $ts !== false ? date('d/m/Y H:i', $ts) : '';
}

/**
 * Append a normalised reservation entry to $pitchData.
 *
 * @param array  $pitchData   The accumulator array (passed by reference).
 * @param array  $row         A DB row with the expected column names.
 * @param bool   $occupied    TRUE for checked-in guests, FALSE for reservations.
 */
 
// Extend any expired departures before rendering the map
$pdo->exec(
    "UPDATE `registrati`
     SET    `Departure DateTime` = DATE_ADD(NOW(), INTERVAL 5 MINUTE)
     WHERE  `Departure DateTime` <= NOW()
       AND  `Active`             = 'Y'"
);

// Push forward any past Arrival DateTimes on prenotazioni so the
// pitch stays green ("arriving-today") until the guest checks in.
$pdo->exec(
    "UPDATE `prenotazioni`
     SET    `Arrival DateTime` = DATE_ADD(NOW(), INTERVAL 5 MINUTE)
     WHERE  `Arrival DateTime` <= NOW()
       AND  `Active`            = 'Y'"
);

$pdo->exec(
    "UPDATE `rimessaggi`
     SET    `Departure DateTime` = DATE_ADD(NOW(), INTERVAL 5 MINUTE)
     WHERE  `Departure DateTime` <= NOW()
       AND  `Active`             = 'Y'"
);

function appendReservation(array &$pitchData, array $row, bool $occupied): void {
    $p = isset($row['Piazzola']) ? (int)$row['Piazzola'] : 0;
    if ($p < 1 || $p > 49) return;

    $pitchData[$p][] = [
        'name'      => $row['Name']      ?? '',
        'arrival'   => fmtDt($row['Arrival DateTime']   ?? null),
        'departure' => fmtDt($row['Departure DateTime'] ?? null),
        'plate'     => $row['Plate']     ?? '',
        'lunghezza' => (float)($row['Lunghezza'] ?? 0),
        'corrente'  => $row['Corrente'] !== null ? (float)$row['Corrente'] : null,
        'occupied'  => $occupied,
    ];
}

// ── Fetch pitch data ──────────────────────────────────────
$pitchData = [];

$columns = "`Name`, `Piazzola`, `Lunghezza`, `Plate`, `Corrente`,
            `Arrival DateTime`, `Departure DateTime`";

// 1. Checked-in guests (registrati)
try {
    $stmt = $pdo->prepare(
        "SELECT {$columns}
         FROM   registrati
         WHERE  `Active`   = 'Y'
           AND  `Piazzola` IS NOT NULL
           AND  `Piazzola` BETWEEN 1 AND 49"
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        appendReservation($pitchData, $row, true);
    }
} catch (PDOException $e) {
    error_log("[mappa.php] registrati query failed: " . $e->getMessage());
}

// 2. Upcoming reservations (prenotazioni — not yet checked in)
//    Only load those whose departure is still in the future.
try {
    $stmt = $pdo->prepare(
        "SELECT {$columns}
         FROM   prenotazioni
         WHERE  `Active`             = 'Y'
           AND  `Piazzola`           IS NOT NULL
           AND  `Piazzola`           BETWEEN 1 AND 49
           AND  `Departure DateTime` >= NOW()"
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        appendReservation($pitchData, $row, false);
    }
} catch (PDOException $e) {
    error_log("[mappa.php] prenotazioni query failed: " . $e->getMessage());
}

// 3. Long-term residents (stanziali — treated as permanently occupied)
try {
    $stmt = $pdo->prepare(
        "SELECT {$columns}
         FROM   stanziali
         WHERE  `Active`   = 'Y'
           AND  `Piazzola` IS NOT NULL
           AND  `Piazzola` BETWEEN 1 AND 49"
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        appendReservation($pitchData, $row, true);
    }
} catch (PDOException $e) {
    error_log("[mappa.php] stanziali query failed: " . $e->getMessage());
}

// 4. Storage guests (rimessaggi — vehicle physically on pitch, treat as occupied)
try {
    $stmt = $pdo->prepare(
        "SELECT {$columns}
         FROM   rimessaggi
         WHERE  `Active`   = 'Y'
           AND  `Piazzola` IS NOT NULL
           AND  `Piazzola` BETWEEN 1 AND 49"
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        appendReservation($pitchData, $row, true);
    }
} catch (PDOException $e) {
    error_log("[mappa.php] rimessaggi query failed: " . $e->getMessage());
}

// Encode for safe inline embedding (escapes </script> injection vectors).
$pitchDataJson = json_encode(
    $pitchData,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
);

// 5. Frozen pitches (kept out of the automatic assignment). If the file is
//    broken the page still opens: it shows a warning instead of the list.
$freezeError = '';
$freezes     = [];
try {
    $freezes = pitchFreezeForBrowser(pitchFreezeLoad(pitchFreezePath()), date('Y-m-d H:i:s'));
} catch (PitchFreezeException $e) {
    error_log('[mappa.php] pitch_freezes.json: ' . $e->getMessage());
    $freezeError = 'File delle esclusioni illeggibile: il motore automatico non partirà finché non viene corretto.';
}
$freezesJson = json_encode(
    $freezes,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
);

?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mappa piazzole | Gestionale</title>
    <link rel="stylesheet" href="../css/mappa.css?v=4.13">
</head>
<body>

<h1>Area Camper Demo | Mappa piazzole</h1>

<!-- ── Navigation ──────────────────────────────────────── -->
<nav class="action-buttons">
    <button class="nav-btn btn-registrati"   data-href="interfaccia.php">Registrati</button>
    <button class="nav-btn btn-prenotazioni" data-href="prenotati_interfaccia.php">Prenotazioni</button>
    <button class="nav-btn btn-usciti"       data-href="usciti_interfaccia.php">Usciti</button>
    <button class="nav-btn btn-mappa"        data-href="mappa.php">Mappa</button>
    <button class="nav-btn btn-stanziali"    data-href="stanziali_interfaccia.php">Stanziali</button>
    <button class="nav-btn btn-rimessaggi"   data-href="rimessaggi_interfaccia.php">Rimessaggi</button>
</nav>

<div class="right-aligned-buttons">
    <button class="nav-btn btn-nuova-registrazione" data-href="registra.php">Nuova registrazione</button>
    <button class="nav-btn btn-nuova-prenotazione"  data-href="prenota.php">Nuova prenotazione</button>
    <button class="nav-btn btn-nuovo-stanziale"     data-href="stanziali.php">Nuovo stanziale</button>
    <button class="nav-btn btn-nuovo-rimessaggio"   data-href="rimessaggi.php">Nuovo rimessaggio</button>
</div>

<!-- ── Map container ───────────────────────────────────── -->
<div id="campingMap">

    <div class="top-row-container">
        <div id="topRow">

            <!-- Filter / datetime panel -->
            <div class="filter-container">
                <input type="datetime-local" id="dateTimePicker" name="dateTimePicker">
                <div id="lengthFilter">
                    <div class="checkbox-container">
                        <label><input type="checkbox" value="5.5"> 5.5 m</label>
                        <label><input type="checkbox" value="6">   6 m</label>
                        <label><input type="checkbox" value="6.5"> 6.5 m</label>
                        <label><input type="checkbox" value="6.8"> 6.8 m</label>
                        <label><input type="checkbox" value="7">   7 m</label>
                        <label><input type="checkbox" value="7.5"> 7.5 m</label>
                        <label><input type="checkbox" value="9">   9 m</label>
                    </div>
                    <p class="pitch-count">Piazzole libere: <span id="freePitchCount">0</span></p>
                </div>

                <!-- "Alloca piazzole": run the engine ONE extra time, now (the timer still runs it every 15 minutes).
                     A check mark appears next to the button and fades within 5 seconds when it worked; a red cross
                     when it did not, with the reason below. The CSRF token is in a data attribute (no inline script
                     allowed by the CSP); behaviour: mappa_engine.js. -->
                <div id="engineBox" class="engine-box" data-csrf="<?= h((string)$_SESSION['csrf_token']) ?>">
                    <div class="engine-row">
                        <button type="button" id="engineRun" class="engine-run">Alloca piazzole</button>
                        <span id="engineResult" class="engine-result" role="status" aria-live="polite"></span>
                    </div>
                    <p id="engineMessage" class="engine-message"></p>
                </div>
            </div>

            <!-- Top-row pitches: DB numbers 45-49 -->
            <div class="pitch top-pitch" id="pitch-49" data-pitch="49">49</div>
            <div class="pitch top-pitch" id="pitch-48" data-pitch="48">48</div>
            <div class="pitch top-pitch" id="pitch-47" data-pitch="47">47</div>
            <div class="pitch top-pitch" id="pitch-46" data-pitch="46">46</div>
            <div class="pitch top-pitch" id="pitch-45" data-pitch="45">45</div>
        </div>
    </div>

    <!-- Dynamically populated columns -->
    <div class="column column_one"   id="column1"></div>
    <div class="column column_two"   id="column2"></div>
    <div class="column column_three" id="column3"></div>
    <div class="column column_four"  id="column4"></div>
    <div class="column column_five"  id="column5"></div>
    <div class="column column_six"   id="column6"></div>
    <div class="column column_seven" id="column7"></div>

    <!-- Right-hand stack (under column 7): the availability table, then the client info box below it.
         One wrapper, so the info box always follows the table whatever its height (no fixed offsets). -->
    <div class="side-stack">

    <!-- Availability by length for the date/time in the picker.
         Filled and kept up to date by mappa_availability.js; PHP only writes the empty table. -->
    <section id="availability" class="availability" aria-labelledby="availabilityTitle">
        <h2 id="availabilityTitle">Piazzole disponibili</h2>
        <p class="avail-moment">Arrivo il <span id="availabilityMoment">—</span>, soggiorno di almeno 24 ore</p>
        <table class="avail-table">
            <thead>
                <tr><th scope="col">Lunghezza</th><th scope="col">Libere</th></tr>
            </thead>
            <tbody></tbody>
        </table>
    </section>

    <!-- Client info panel (hidden until a pitch is clicked; closed by a click anywhere else, see mappa.js) -->
    <div id="clientInfo" hidden></div>

    </div><!-- /.side-stack -->
</div>

<!-- Server-side pitch data embedded as a data attribute — no inline script needed.
     JSON_HEX_* flags ensure the value is safe inside a double-quoted HTML attribute. -->
<div id="pitchDataStore"
     data-pitches="<?= htmlspecialchars($pitchDataJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
     hidden></div>
<!-- ── Frozen pitches: sidebar ─────────────────────────────
     A pitch listed here is kept out of the automatic assignment for the
     chosen period: nobody is placed on it, and a reservation already on
     it is moved elsewhere (the pitch is emptied). Data and CSRF token travel in data attributes (no inline
     script allowed by the CSP); the behaviour is in mappa_freeze.js. -->
<div id="freezeStore"
     data-freezes="<?= htmlspecialchars($freezesJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
     data-csrf="<?= h((string)$_SESSION['csrf_token']) ?>"
     hidden></div>

<button type="button" id="freezeToggle" class="freeze-toggle" aria-controls="freezePanel" aria-expanded="false">
    Esclusioni <span id="freezeCount" class="freeze-count">0</span>
</button>

<aside id="freezePanel" class="freeze-panel" aria-label="Piazzole escluse dall'assegnazione automatica" hidden>
    <h2>Piazzole escluse dall'automatismo</h2>
    <p class="freeze-help">
        Una piazzola esclusa resta <strong>vuota</strong> nel periodo scelto: non viene assegnata a nessuno e le
        prenotazioni che la occupano in quel periodo vengono spostate altrove (se non c'è posto restano senza piazzola).
        Con "Fino a riattivazione" vale per tutte le prenotazioni, in qualsiasi data, finché la piazzola non viene riattivata.
        Con "Ripeti ogni settimana" vale solo nei giorni e negli orari scelti
        (ad esempio ogni domenica fino alle 14:15).
        Cliccare una piazzola sulla mappa per compilare il modulo.
    </p>

    <?php if ($freezeError !== ''): ?>
        <p class="freeze-error" role="alert"><?= h($freezeError) ?></p>
    <?php endif; ?>

    <form id="freezeForm" class="freeze-form" autocomplete="off">
        <!-- Pitch picker: a collapsible grid of checkboxes (several pitches at once).
             Native <details> opens and closes without any script. All 49 pitches are chosen
             here in the same way: a pitch the manager never wants assigned (45-49) is simply frozen
             "Fino a riattivazione" like any other. mappa_freeze.js colours each chip by how many
             rules the pitch already has. -->
        <div class="freeze-field">
            <span class="freeze-field-label">Piazzole</span>
            <details id="freezePicker" class="freeze-picker">
                <summary id="freezePickerSummary">Scegli le piazzole</summary>
                <div class="freeze-picker-grid">
                    <?php for ($n = 1; $n <= 49; $n++): ?>
                        <label class="freeze-opt">
                            <input type="checkbox" name="pitches[]" value="<?= $n ?>">
                            <span><?= $n ?></span>
                        </label>
                    <?php endfor; ?>
                </div>
                <p class="freeze-legend">
                    <span class="freeze-swatch freeze-swatch--one"></span> una regola
                    <span class="freeze-swatch freeze-swatch--multi"></span> più regole
                    <span class="freeze-swatch freeze-swatch--pick"></span> selezionata
                </p>
                <button type="button" id="freezePickerClear" class="freeze-link">Deseleziona tutte</button>
            </details>
        </div>
        <label>Dal
            <input type="date" id="freezeFrom" name="from" required>
        </label>
        <label>Al (escluso)
            <input type="date" id="freezeTo" name="to">
        </label>
        <label class="freeze-check">
            <input type="checkbox" id="freezeForever" name="forever" value="1">
            Fino a riattivazione
        </label>

        <!-- Weekly repeat. Off: the freeze covers every day of the period. On: only the chosen weekdays, all day or
             between two times; the period above becomes the time the repetition is valid. -->
        <div class="freeze-field freeze-repeat">
            <label class="freeze-check">
                <input type="checkbox" id="freezeRepeat" name="repeat" value="1">
                Ripeti ogni settimana
            </label>
            <div id="freezeRepeatBox" class="freeze-repeat-box" hidden>
                <span class="freeze-field-label">Giorni</span>
                <div class="freeze-days">
                    <?php foreach (['1' => 'Lun', '2' => 'Mar', '3' => 'Mer', '4' => 'Gio', '5' => 'Ven', '6' => 'Sab', '7' => 'Dom'] as $dayNumber => $dayName): ?>
                        <label class="freeze-opt">
                            <input type="checkbox" name="weekdays[]" value="<?= $dayNumber ?>">
                            <span><?= $dayName ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="freeze-check">
                    <input type="checkbox" id="freezeAllDay" name="all_day" value="1" checked>
                    Tutto il giorno
                </label>
                <div id="freezeHours" class="freeze-hours" hidden>
                    <label>Dalle
                        <input type="time" id="freezeTimeFrom" name="time_from">
                    </label>
                    <label>Alle
                        <input type="time" id="freezeTimeTo" name="time_to">
                    </label>
                </div>
                <p class="freeze-help freeze-repeat-help">
                    Nei giorni scelti la piazzola è chiusa dall'orario di inizio a quello di fine. Chi dorme la notte
                    precedente non può usarla se non può lasciarla prima dell'inizio: quella notte conta come occupata
                    anche senza veicolo. Gli arrivi riprendono dall'orario di fine.
                </p>
            </div>
        </div>
        <label>Nota
            <input type="text" id="freezeNote" name="note" maxlength="120" placeholder="es. Rossi, prenotato al telefono">
        </label>
        <button type="submit" id="freezeSubmit" class="freeze-submit"<?= $freezeError !== '' ? ' disabled' : '' ?>>Escludi piazzola</button>
        <p id="freezeMessage" class="freeze-message" role="status" aria-live="polite"></p>
    </form>

    <h3>Esclusioni attuali</h3>

    <!-- Bulk bar: shown by mappa_freeze.js only when the list has entries.
         Rows are selected by clicking them (blue). "Seleziona tutte" selects/deselects every row;
         the button acts on the selected rows. -->
    <div id="freezeBulk" class="freeze-bulk" hidden>
        <button type="button" id="freezeSelectAll" class="freeze-link">Seleziona tutte</button>
        <button type="button" id="freezeBulkRemove" class="freeze-remove freeze-bulk-btn" disabled>Riattiva selezionate</button>
    </div>
    <ul id="freezeList" class="freeze-list" role="listbox" aria-multiselectable="true" aria-label="Esclusioni attuali"></ul>
</aside>

<script src="../js/mappa.js?v=4.10"></script>
<script src="../js/mappa_freeze.js?v=4.9"></script>
<script src="../js/mappa_engine.js?v=4.8"></script>
<script src="../js/mappa_availability.js?v=2.2"></script>

</body>
</html>