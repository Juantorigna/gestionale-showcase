<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';

require dirname(__DIR__, 2) . '/app/includes/db.php';



/** "DD/MM/YYYY HH:MM" → "YYYY-MM-DD HH:MM:SS" or null. */

function parseItalianDateTime(string $input): ?string

{

    $input = trim($input);

    if ($input === '') return null;

    $dt = DateTime::createFromFormat('d/m/Y H:i', $input);

    return ($dt && $dt->format('d/m/Y H:i') === $input)

        ? $dt->format('Y-m-d H:i:s')

        : null;

}



/** Generate a three-letter + five-digit reservation code (AAA12345). */

function generateRegistrationCode(): string

{

    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    return $alpha[random_int(0, 25)]

         . $alpha[random_int(0, 25)]

         . $alpha[random_int(0, 25)]

         . str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);

}



// ============================================================

//  POST — INSERT path

// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'insert') {



    // ── CSRF ───────────────────────────────────────────────

    if (

        empty($_POST['csrf_token'])    ||

        empty($_SESSION['csrf_token']) ||

        !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])

    ) {

        error_log('[prenota.php] CSRF token mismatch.');

        header('Location: prenota.php?error=csrf');

        exit();

    }



    // ── Registration code — must match session value ───────

    $registrationCode = trim((string)($_POST['registration_code'] ?? ''));

    $registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

    $expectedCode     = $_SESSION['prenota_new_reg_code'] ?? '';



    if (

        $registrationCode === ''            ||

        strlen($registrationCode) > 50      ||

        $expectedCode === ''                ||

        !hash_equals($expectedCode, $registrationCode)

    ) {

        error_log("[prenota.php] Registration code mismatch or missing.");

        header('Location: prenota.php?error=invalid_code');

        exit();

    }



    // ── Name — required ────────────────────────────────────

    $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 100);

    if ($name === '') {

        header('Location: prenota.php?error=name_required');

        exit();

    }



    // ── Plate — required ───────────────────────────────────

    $plate = mb_substr(trim((string)($_POST['plate'] ?? '')), 0, 20);

    if ($plate === '') {

        header('Location: prenota.php?error=plate_required');

        exit();

    }



    // ── Nationality ────────────────────────────────────────

    $nationality = mb_substr(trim((string)($_POST['nationality'] ?? '')), 0, 100);



    // ── Quanti — integer 1-10 ──────────────────────────────

    $quanti = 1;

    if (isset($_POST['quanti']) && is_numeric($_POST['quanti'])) {

        $qv = (int)$_POST['quanti'];

        if ($qv >= 1 && $qv <= 10) $quanti = $qv;

    }



    // ── Telefono — digits only ─────────────────────────────

    $rawPhone = trim((string)($_POST['telefono'] ?? ''));

    $telefono = preg_replace('/\D/', '', $rawPhone);

    $telefono = $telefono !== '' ? mb_substr($telefono, 0, 20) : null;



    // ── Mail ───────────────────────────────────────────────

    $rawMail = mb_substr(trim((string)($_POST['mail'] ?? '')), 0, 255);

    $mail    = ($rawMail !== '' && filter_var($rawMail, FILTER_VALIDATE_EMAIL))

               ? $rawMail : null;



    // ── Category — whitelist ───────────────────────────────

    $allowedCategories = ['Camper/Van', 'Caravan'];

    $category = trim((string)($_POST['category'] ?? ''));

    if (!in_array($category, $allowedCategories, true)) $category = 'Camper/Van';



    // ── Lunghezza — positive float; accept Italian comma ───

    $lunghezza = null;

    if (!empty($_POST['lunghezza'])) {

        $rawLung = str_replace(',', '.', trim((string)$_POST['lunghezza']));

        if (is_numeric($rawLung) && (float)$rawLung > 0.0) {

            $lunghezza = round((float)$rawLung, 2);

        }

    }

    if ($lunghezza === null) {

        header('Location: prenota.php?error=lunghezza_required');

        exit();

    }



    // ── Piazzola — integer 1-49 or null ───────────────────

    $piazzola = null;

    if (!empty($_POST['piazzola']) && is_numeric($_POST['piazzola'])) {

        $pv = (int)$_POST['piazzola'];

        if ($pv >= 1 && $pv <= 49) $piazzola = $pv;

    }



    // ── Pitch Locked — 'Y' or 'N' ─────────────────────────

    // 'Y' tells the pitch engine never to move this reservation off its pitch.

    // An unchecked checkbox is not sent at all, hence isset(). A lock without a

    // pitch would mean nothing, so it is forced to 'N' here on the server: the

    // JavaScript that disables the box is only a convenience, not a guarantee.

    $pitchLocked = (isset($_POST['pitchLocked']) && $piazzola !== null) ? 'Y' : 'N';



    // ── Corrente — integer whitelist (prenotazioni uses INT)

    $allowedCorrente = [4,5,6,7,8,9,10,11,12,13,14,15,16];

    $corrente = null;

    if (isset($_POST['corrente']) && is_numeric($_POST['corrente'])) {

        $cv = (int)$_POST['corrente'];

        if (in_array($cv, $allowedCorrente, true)) $corrente = $cv;

    }



    // ── Notes ──────────────────────────────────────────────

    $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 200);



    // ── Paid / Amount ──────────────────────────────────────

    $paid   = isset($_POST['paid']) ? 'Y' : 'N';

    $amount = null;

    if ($paid === 'Y' && isset($_POST['amount']) && is_numeric($_POST['amount'])) {

        $av = round((float)$_POST['amount'], 2);

        if ($av >= 0) $amount = $av;

    }



    // ── Has Car ────────────────────────────────────────────

    $hasCar = isset($_POST['hasCar']) ? 'Y' : 'N';



    // ── Arrival / Departure DateTime ───────────────────────

    $arrivalDT = parseItalianDateTime((string)($_POST['arrivalDateTime'] ?? ''));

    if ($arrivalDT === null) {

        header('Location: prenota.php?error=arrival_required');

        exit();

    }

    $departureDT = parseItalianDateTime((string)($_POST['departureDateTime'] ?? ''));



    // ── Total Charge (JS-calculated, informational) ────────

    $totalCharge = null;

    if (isset($_POST['totalCharge']) && is_numeric($_POST['totalCharge'])) {

        $tc = round((float)$_POST['totalCharge'], 2);

        if ($tc >= 0) $totalCharge = $tc;

    }



    // ── INSERT into prenotazioni ───────────────────────────

    try {

        $stmt = $pdo->prepare(

            "INSERT INTO `prenotazioni` (

                `Registration Code`,

                `Name`,

                `Nationality`,

                `Telefono`,

                `Mail`,

                `Quanti`,

                `Category`,

                `Caravan Confirmation`,

                `Lunghezza`,

                `Plate`,

                `Piazzola`,

                `Corrente`,

                `Notes`,

                `Paid`,

                `Amount`,

                `Has Car`,

                `Arrival DateTime`,

                `Departure DateTime`,

                `Total Charge`,

                `Timestamp`,

                `Data Consent`,

                `Mail Sent`,

                `Today Mail`,

                `Active`,

                `Pitch Locked`

            ) VALUES (

                :registration_code,

                :name,

                :nationality,

                :telefono,

                :mail,

                :quanti,

                :category,

                'N',

                :lunghezza,

                :plate,

                :piazzola,

                :corrente,

                :notes,

                :paid,

                :amount,

                :has_car,

                :arrival_dt,

                :departure_dt,

                :total_charge,

                CURDATE(),

                '',

                'N',

                'N',

                'Y',

                :pitch_locked

            )"

        );



        $stmt->execute([

            ':registration_code' => $registrationCode,

            ':name'              => $name,

            ':nationality'       => $nationality !== '' ? $nationality : null,

            ':telefono'          => $telefono,

            ':mail'              => $mail,

            ':quanti'            => $quanti,

            ':category'          => $category,

            ':lunghezza'         => $lunghezza,

            ':plate'             => $plate,

            ':piazzola'          => $piazzola,

            ':corrente'          => $corrente,

            ':notes'             => $notes !== '' ? $notes : null,

            ':paid'              => $paid,

            ':amount'            => $amount,

            ':has_car'           => $hasCar,

            ':arrival_dt'        => $arrivalDT,

            ':departure_dt'      => $departureDT,

            ':total_charge'      => $totalCharge,

            ':pitch_locked'      => $pitchLocked,

        ]);



        // Clear session code — next visit to GET generates a fresh one

        unset($_SESSION['prenota_new_reg_code']);



        header('Location: prenotati_interfaccia.php');

        exit();



    } catch (PDOException $e) {

        // SQLSTATE 23000 = integrity constraint violation (duplicate code)

        if ($e->getCode() === '23000') {

            error_log("[prenota.php] Duplicate registration code: {$registrationCode}");

            unset($_SESSION['prenota_new_reg_code']); // force fresh code on retry

            header('Location: prenota.php?error=code_conflict');

            exit();

        }

        error_log("[prenota.php] INSERT failed: " . $e->getMessage());

        header('Location: prenota.php?error=db_error');

        exit();

    }

}



// ============================================================

//  GET — Render form

// ============================================================



// Generate a fresh code only if one is not already staged

if (empty($_SESSION['prenota_new_reg_code'])) {

    $_SESSION['prenota_new_reg_code'] = generateRegistrationCode();

}

$regCode = $_SESSION['prenota_new_reg_code'];



// Error message mapping

$errorMessages = [

    'name_required'      => 'Il campo Nominativo è obbligatorio.',

    'plate_required'     => 'Il campo Targa è obbligatorio.',

    'lunghezza_required' => 'Il campo Lunghezza è obbligatorio.',

    'arrival_required'   => 'Selezionare una data di arrivo valida.',

    'db_error'           => 'Errore durante il salvataggio. Contatta l\'amministratore.',

    'code_conflict'      => 'Codice prenotazione già esistente. Ricaricare la pagina.',

    'csrf'               => 'Token di sicurezza non valido. Ricaricare la pagina.',

    'invalid_code'       => 'Codice non valido. Ricaricare la pagina.',

];



$errorMsg = '';

if (isset($_GET['error']) && array_key_exists($_GET['error'], $errorMessages)) {

    $errorMsg = $errorMessages[$_GET['error']];

}



$csrf = h($_SESSION['csrf_token']);

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Nuova prenotazione — Gestionale</title>

    <link rel="stylesheet" href="../css/prenota.css?v=4.1">

</head>

<body>



    <h1>Nuova prenotazione</h1>



    <?php if ($errorMsg !== ''): ?>

        <p class="error-msg"><?= h($errorMsg) ?></p>

    <?php endif; ?>



    <form id="prenota-form" action="prenota.php" method="post">

        <input type="hidden" name="form_action"       value="insert">

        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

        <input type="hidden" name="registration_code" value="<?= h($regCode) ?>">



        <div class="form-section">



            <!-- Registration code — display only, value carried via hidden field above -->

            <input type="text" id="registrationCode" readonly

                   class="readonly-code"

                   value="<?= h($regCode) ?>">



            <label for="name">Nominativo:</label>

            <input type="text" id="name" name="name" required maxlength="100">



            <label for="nationality">Nazionalità:</label>

            <input type="text" id="nationality" name="nationality" maxlength="100">



            <label for="quanti">Quanti?:</label>

            <select id="quanti" name="quanti" required>

                <option value="1">1</option>

                <option value="2">2</option>

                <option value="3">3</option>

                <option value="4">4</option>

            </select>



            <label for="telefono">Telefono:</label>

            <input type="text" id="telefono" name="telefono" maxlength="20" inputmode="numeric">



            <label for="mail">E-mail:</label>

            <input type="email" id="mail" name="mail" maxlength="255">



            <label for="category">Categoria:</label>

            <select id="category" name="category">

                <option value="Camper/Van">Camper/Van</option>

                <option value="Caravan">Caravan</option>

            </select>



            <label for="lunghezza">Lunghezza:</label>

            <input type="text" id="lunghezza" name="lunghezza" required

                   maxlength="6" inputmode="decimal" placeholder="es. 6.5">



            <label for="plate">Targa:</label>

            <input type="text" id="plate" name="plate" required maxlength="20">



            <label for="piazzola">Piazzola:</label>

            <select id="piazzola" name="piazzola">

                <option value="" selected>-</option>

                <?php for ($i = 1; $i <= 49; $i++): ?>

                    <option value="<?= $i ?>"><?= $i ?></option>

                <?php endfor; ?>

            </select>



            <label for="corrente">Corrente:</label>

            <select id="corrente" name="corrente">

                <option value="4">4 - 900W - 0€</option>

                <option value="7">7 - 1.61Kw - 5€</option>

                <option value="10">10 - 2.3Kw - 10€</option>

                <option value="" selected>-</option>

            </select>



        </div><!-- /.form-section (upper fields) -->



        <!-- Notes -->

        <div class="form-section">

            <label for="notes">Note:</label>

            <textarea id="notes" name="notes" rows="4"

                      class="notes-box" maxlength="200"

                      placeholder="Inserisci eventuali note qui…"></textarea>

        </div>



        <!-- Checkboxes row -->

        <div class="checkboxes-container">



            <div class="form-section">

                <label for="paid">Ha già pagato?</label>

                <input type="checkbox" id="paid" name="paid">

            </div>



            <div class="form-section" id="amountSection" hidden>

                <label for="amount">Ammontare pagato</label>

                <input type="number" id="amount" name="amount" disabled

                       list="amountSuggestions"

                       min="0" step="0.5" placeholder="Importo pagato">

                <datalist id="amountSuggestions">

                    <option value="20.00">

                    <option value="40.00">

                    <option value="60.00">

                    <option value="80.00">

                    <option value="100.00">

                    <option value="120.00">

                    <option value="140.00">

                    <option value="160.00">

                    <option value="180.00">

                </datalist>

            </div>



            <div class="form-section">

                <label for="hasCar">Cliente con auto:</label>

                <input type="checkbox" id="hasCar" name="hasCar">

            </div>



            <!-- Pitch lock: the engine never moves this reservation off the chosen

                 pitch. Disabled until a pitch is chosen (js/pitch_lock.js). -->

            <div class="form-section">

                <label for="pitchLocked" title="Il motore di assegnazione non sposterà questa prenotazione">Non spostare da questa piazzola:</label>

                <input type="checkbox" id="pitchLocked" name="pitchLocked" disabled>

            </div>



        </div><!-- /.checkboxes-container -->



        <!-- Backdrop lives inside the form, same as edit.php -->

        <div id="datePickerBackdrop" hidden></div>



        <!-- Date / time — side by side -->

        <div class="form-section date-time-section">



            <div class="date-time-container">

                <label for="arrivalDateTime">Arrival Date and Time:</label>

                <input type="text" id="arrivalDateTime" name="arrivalDateTime"

                       class="date-time-input" readonly>

            </div>



            <div class="date-time-container">

                <label for="departureDateTime">Departure Date and Time:</label>

                <input type="text" id="departureDateTime" name="departureDateTime"

                       class="date-time-input" readonly>

            </div>



        </div>



        <!-- Total charge -->

        <div class="form-section">

            <label for="totalCharge">Total Charge (€):</label>

            <input type="text" id="totalCharge" name="totalCharge" readonly>

        </div>



        <button type="submit">Salva prenotazione</button>



    </form>



    <!-- Date picker panel — outside the form, same as edit.php -->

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

                        <th>Dom</th>

                        <th>Lun</th>

                        <th>Mar</th>

                        <th>Mer</th>

                        <th>Gio</th>

                        <th>Ven</th>

                        <th>Sab</th>

                    </tr>

                </thead>

                <tbody id="calendarBody"></tbody>

            </table>

        </div>



        <div class="time-picker">

            <div class="time-section" id="hourPicker"></div>

            <div class="time-section" id="minutePicker"></div>

        </div>



        <button type="button" id="closeDatePicker">Done</button>



    </div>



    <script src="../js/prenota.js?v=4.2.2" defer></script>
    <script src="../js/billing.js?v=4.2.2" defer></script>

    <script src="../js/pitch_lock.js?v=4.1" defer></script>


</body>

</html>