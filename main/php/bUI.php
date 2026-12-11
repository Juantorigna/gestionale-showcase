<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';
require dirname(__DIR__, 2) . '/app/includes/config_store.php';

// ============================================================
//  bUI.php — hand-made blocks (dates, times, lengths)
//
//  config2.json has two owners (see app/includes/config_store.php):
//    • this page writes the top-level keys = HAND-MADE blocks;
//    • the pitch engine writes the "auto" object = AUTOMATIC blocks.
//  This page never writes "auto" itself: validation refuses that key and
//  configSaveManual() copies the existing "auto" object into every save.
//  It shows the automatic blocks, each with a remove button. Removing one adds it to the
//  hand-made key "autoDismissed" (the engine then never writes it again) and configSaveManual()
//  takes it out of "auto" right away. Nothing else in "auto" is touched.
//
//  The file path (production Windows path, or the dev override) comes from
//  configStorePath(). The form reads the data from this same page
//  (bUI.php?data=1), not from config2.php: config2.php returns the MERGED
//  view meant for the public form, and merged data would turn automatic
//  blocks into hand-made ones on the next save.
// ============================================================

define('CONFIG_READ_URL', 'bUI.php?data=1');


// ============================================================
//  GET ?data=1 — the two parts of the file, for the page's JavaScript
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['data'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    try {
        $file = configRead(configStorePath());
    } catch (ConfigStoreException $e) {
        error_log('[bUI.php] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Impossibile leggere la configurazione.']);
        exit();
    }

    $auto = is_array($file['auto'] ?? null) ? $file['auto'] : [];
    unset($file['auto']);
    echo json_encode(['manual' => (object) $file, 'auto' => (object) $auto], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}


// ============================================================
//  POST handler — validate + save the hand-made part
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    // CSRF check (token sent via X-CSRF-Token header)
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        echo json_encode(['error' => 'Token CSRF non valido.']);
        exit();
    }

    // Read raw body
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Corpo della richiesta vuoto.']);
        exit();
    }

    // Reject excessively large payloads (256 KB should be more than enough)
    if (strlen($raw) > CONFIG_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(['error' => 'Payload troppo grande (max 256 KB).']);
        exit();
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'JSON non valido.']);
        exit();
    }

    // Validate structure (the key "auto" is refused here: only the engine writes it)
    $err = configValidateManual($data);
    if ($err !== null) {
        http_response_code(422);
        echo json_encode(['error' => $err]);
        exit();
    }

    // Locked, atomic save of the hand-made part; the engine's "auto" part is preserved.
    try {
        configSaveManual(configStorePath(), $data);
    } catch (ConfigStoreException $e) {
        error_log('[bUI.php] Failed to save config: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Impossibile salvare la configurazione.']);
        exit();
    }

    echo json_encode(['message' => 'Configurazione salvata con successo.']);
    exit();
}


// ============================================================

//  GET handler — render HTML form

// ============================================================

$csrf = h($_SESSION['csrf_token']);

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="csrf-token"      content="<?= $csrf ?>">

    <meta name="config-read-url" content="<?= h(CONFIG_READ_URL) ?>">

    <title>Area Camper Demo — Blocco Date</title>

    <link rel="stylesheet" href="../css/bUI.css?v=4.4">

</head>

<body>



<div class="form-container">



    <h1>Configurazione blocco date e orari</h1>



    <button type="button" class="back-btn" id="backBtn">← Torna a Prenotazioni</button>



    <form id="resForm">



        <!-- ── Disabled arrival dates ──────────────────────── -->

        <div class="form-section" data-section="disabledArrival">

            <label>Date arrivo disabilitate:</label>

            <div class="json-display" id="displayDisabledArrival"></div>

            <div class="input-row">

                <div class="input-pair">

                    <input type="text" id="disabledArrival" class="date-time-input" readonly

                           placeholder="Seleziona data">

                </div>

                <button type="button" class="add-btn" data-target="disabledArrival">+ Aggiungi</button>

            </div>

        </div>



        <!-- ── Disabled departure dates ────────────────────── -->

        <div class="form-section" data-section="disabledDeparture">

            <label>Date partenza disabilitate:</label>

            <div class="json-display" id="displayDisabledDeparture"></div>

            <div class="input-row">

                <div class="input-pair">

                    <input type="text" id="disabledDeparture" class="date-time-input" readonly

                           placeholder="Seleziona data">

                </div>

                <button type="button" class="add-btn" data-target="disabledDeparture">+ Aggiungi</button>

            </div>

        </div>



        <!-- ── General reception hours ─────────────────────── -->

        <div class="form-section" data-section="receptionHours">

            <label>Orari generali reception:</label>

            <div class="json-display" id="displayReceptionHours"></div>

            <div class="input-row">

                <div class="input-pair">

                    <input type="text" id="receptionHours"    class="date-time-input" readonly

                           placeholder="Ora inizio">

                    <input type="text" id="receptionHoursEnd" class="date-time-input" readonly

                           placeholder="Ora fine">

                </div>

                <button type="button" class="add-btn" data-target="receptionHours">+ Aggiungi</button>

            </div>

        </div>



        <!-- ── Arrival time restrictions ───────────────────── -->

        <div class="form-section" data-section="arrivalRestrictions">

            <label>Modifica range orari arrivi ATTIVI:</label>

            <div class="json-display" id="displayArrivalRestrictions"></div>

            <div class="input-row">

                <div class="input-pair">

                    <input type="text" id="arrivalRestrictions"  class="date-time-input" readonly

                           placeholder="Data + ora inizio">

                    <input type="text" id="arrivalRestrictions2" class="date-time-input" readonly

                           placeholder="Data + ora fine">

                </div>

                <button type="button" class="add-btn" data-target="arrivalRestrictions">+ Aggiungi</button>

            </div>

        </div>



        <!-- ── Vehicle length restrictions ─────────────────── -->

        <div class="form-section" data-section="lengthRestrictions">

            <label>Disabilita lunghezze camper (range date + lunghezza):</label>

            <div class="json-display" id="displayLengthRestrictions"></div>

            <div class="input-row">

                <div class="input-pair">

                    <input type="text" id="lengthRestrictionsStart" class="date-time-input" readonly

                           placeholder="Data inizio">

                    <input type="text" id="lengthRestrictionsEnd"   class="date-time-input" readonly

                           placeholder="Data fine">



                    <button type="button" class="time-toggle-btn" id="lengthTimeToggle"

                            title="Aggiungi fascia oraria (opzionale, solo se data inizio e fine coincidono)" hidden>&#128339;</button>



                    <input type="text" id="lengthTimeStart" class="date-time-input" readonly

                           placeholder="Ora inizio" hidden>

                    <input type="text" id="lengthTimeEnd"   class="date-time-input" readonly

                           placeholder="Ora fine" hidden>



                    <div class="dropdown" id="lengthDropdown">

                        <div class="dropdown-selected" id="dropdownSelected">Seleziona lunghezza ▾</div>

                        <div class="dropdown-options" id="dropdownOptions">

                            <div data-value="5.0">5.0 m</div>

                            <div data-value="5.2">5.2 m</div>

                            <div data-value="5.4">5.4 m</div>

                            <div data-value="5.6">5.6 m</div>

                            <div data-value="5.8">5.8 m</div>

                            <div data-value="6.0">6.0 m</div>

                            <div data-value="6.2">6.2 m</div>

                            <div data-value="6.4">6.4 m</div>

                            <div data-value="6.6">6.6 m</div>

                            <div data-value="6.8">6.8 m</div>

                            <div data-value="7.0">7.0 m</div>

                            <div data-value="7.2">7.2 m</div>

                            <div data-value="7.4">7.4 m</div>

                            <div data-value="7.6">7.6 m</div>

                            <div data-value="7.8">7.8 m</div>

                            <div data-value="8.0">8.0 m</div>

                        </div>

                    </div>

                </div>

                <button type="button" class="add-btn" data-target="lengthRestrictions">+ Aggiungi</button>

            </div>

        </div>



        <!-- ── Automatic blocks (read-only, written by the pitch engine) ── -->
        <div class="form-section" data-section="autoBlocks">
            <label>Blocchi automatici (gestiti dal sistema, puoi eliminarli con la croce):</label>
            <div class="json-display" id="displayAutoBlocks"></div>
        </div>

        <button type="submit" class="submit-btn" id="submitBtn">Conferma modifiche</button>



    </form>

</div>



<!-- ════════════════════════════════════════════════════════════

     Date / Time picker — singleton modal.

     Hidden by default via hidden attribute; JS toggles el.hidden.

     No inline onclick — all wired in bUI.js.

     ════════════════════════════════════════════════════════════ -->

<div id="datePickerBackdrop" hidden></div>



<div id="datePicker" hidden>

    <div id="calendar">

        <div class="calendar-header">

            <button type="button" data-month-change="-1">&lt;</button>

            <span id="currentMonthYear"></span>

            <button type="button" data-month-change="1">&gt;</button>

        </div>

        <table id="calendarTable">

            <thead>

                <tr>

                    <th>Dom</th><th>Lun</th><th>Mar</th><th>Mer</th>

                    <th>Gio</th><th>Ven</th><th>Sab</th>

                </tr>

            </thead>

            <tbody id="calendarBody"></tbody>

        </table>

    </div>



    <div class="time-picker" id="timePicker" hidden>

        <div class="time-section" id="hourPicker"></div>

        <div class="time-section" id="minutePicker"></div>

    </div>



    <p id="pickerWarning" hidden>Seleziona prima una data e/o un orario.</p>



    <button type="button" id="closeDatePicker">Conferma</button>

</div>



<script src="../js/bUI.js?v=4.4" defer></script>

</body>

</html>