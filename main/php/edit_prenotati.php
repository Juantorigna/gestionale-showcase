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



/** "YYYY-MM-DD HH:MM:SS" → "DD/MM/YYYY HH:MM" or empty string. */

function formatItalianDT(?string $dbDt): string

{

    if (!$dbDt) return '';

    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $dbDt);

    return $dt ? $dt->format('d/m/Y H:i') : '';

}



// ============================================================

//  UPDATE path

// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'update') {



    if (

        empty($_POST['csrf_token'])    ||

        empty($_SESSION['csrf_token']) ||

        !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])

    ) {

        http_response_code(403);

        exit('CSRF token non valido.');

    }



    $registrationCode = trim((string)($_POST['registration_code'] ?? ''));

    $registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

    

    if ($registrationCode === '' || strlen($registrationCode) > 50) {

        header('Location: prenotati_interfaccia.php?error=invalid_code');

        exit();

    }



    // Category — whitelist

    $allowedCategories = ['Camper/Van', 'Caravan'];

    $category = trim((string)($_POST['category'] ?? ''));

    if (!in_array($category, $allowedCategories, true)) $category = 'Camper/Van';



    // Quanti — integer 1–4

    $quanti = null;

    if (!empty($_POST['quanti']) && is_numeric($_POST['quanti'])) {

        $qv = (int)$_POST['quanti'];

        if ($qv >= 1 && $qv <= 4) $quanti = $qv;

    }



    // Lunghezza — positive float up to 25 m

    $lunghezza = null;

    if (isset($_POST['lunghezza']) && is_numeric($_POST['lunghezza'])) {

        $lv = (float)$_POST['lunghezza'];

        if ($lv > 0 && $lv <= 25) $lunghezza = round($lv, 2);

    }



    // Corrente — integer whitelist (prenotazioni.Corrente is INT)

    $allowedCorrente = [4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16];

    $corrente = null;

    if (isset($_POST['corrente']) && is_numeric($_POST['corrente'])) {

        $cv = (int)$_POST['corrente'];

        if (in_array($cv, $allowedCorrente, true)) $corrente = $cv;

    }



    // Piazzola — integer 1–49

    $piazzola = null;

    if (!empty($_POST['piazzola']) && is_numeric($_POST['piazzola'])) {

        $pv = (int)$_POST['piazzola'];

        if ($pv >= 1 && $pv <= 49) $piazzola = $pv;

    }



    // Pitch Locked — 'Y' only when the box is ticked AND a pitch is set.

    // Same rule as prenota.php: removing the pitch also removes the lock.

    $pitchLocked = (isset($_POST['pitchLocked']) && $piazzola !== null) ? 'Y' : 'N';



    // Free-text fields

    $name        = mb_substr(trim((string)($_POST['name']        ?? '')), 0, 100);

    $nationality = mb_substr(trim((string)($_POST['nationality'] ?? '')), 0, 100);

    $plate       = mb_substr(trim((string)($_POST['plate']       ?? '')), 0, 20);

    $notes       = mb_substr(trim((string)($_POST['notes']       ?? '')), 0, 200);



    // Phone: digits only

    $rawPhone = trim((string)($_POST['telefono'] ?? ''));

    $telefono = preg_replace('/\D/', '', $rawPhone);

    $telefono = $telefono !== '' ? mb_substr($telefono, 0, 20) : null;



    // Email: validate format

    $rawMail = mb_substr(trim((string)($_POST['mail'] ?? '')), 0, 255);

    $mail    = ($rawMail !== '' && filter_var($rawMail, FILTER_VALIDATE_EMAIL)) ? $rawMail : null;



    if ($name === '') {

        $_SESSION['edit_prenotati_code'] = $registrationCode;

        header('Location: edit_prenotati.php?error=name_required');

        exit();

    }



    $paid   = isset($_POST['paid'])   ? 'Y' : 'N';

    $hasCar = isset($_POST['hasCar']) ? 'Y' : 'N';



    $amount = null;

    if ($paid === 'Y' && isset($_POST['amount']) && is_numeric($_POST['amount'])) {

        $av = round((float)$_POST['amount'], 2);

        if ($av >= 0) $amount = $av;

    }



    $arrivalDT   = parseItalianDateTime((string)($_POST['arrivalDateTime']   ?? ''));

    $departureDT = parseItalianDateTime((string)($_POST['departureDateTime'] ?? ''));



    $totalCharge = null;

    if (isset($_POST['totalCharge']) && is_numeric($_POST['totalCharge'])) {

        $tc = round((float)$_POST['totalCharge'], 2);

        if ($tc >= 0) $totalCharge = $tc;

    }



    try {

        $stmt = $pdo->prepare(

            "UPDATE `prenotazioni` SET

                `Name`               = :name,

                `Nationality`        = :nationality,

                `Telefono`           = :telefono,

                `Mail`               = :mail,

                `Quanti`             = :quanti,

                `Category`           = :category,

                `Lunghezza`          = :lunghezza,

                `Plate`              = :plate,

                `Piazzola`           = :piazzola,

                `Pitch Locked`       = :pitch_locked,

                `Corrente`           = :corrente,

                `Notes`              = :notes,

                `Paid`               = :paid,

                `Amount`             = :amount,

                `Has Car`            = :has_car,

                `Arrival DateTime`   = :arrival_dt,

                `Departure DateTime` = :departure_dt,

                `Total Charge`       = :total_charge

             WHERE `Registration Code` = :code

               AND `Active`            = 'Y'

             LIMIT 1"

        );

        $stmt->execute([

            ':name'        => $name,

            ':nationality' => $nationality !== '' ? $nationality : null,

            ':telefono'    => $telefono,

            ':mail'        => $mail,

            ':quanti'      => $quanti,

            ':category'    => $category,

            ':lunghezza'   => $lunghezza,

            ':plate'       => $plate !== '' ? $plate : null,

            ':piazzola'    => $piazzola,

            ':pitch_locked'=> $pitchLocked,

            ':corrente'    => $corrente,

            ':notes'       => $notes !== '' ? $notes : null,

            ':paid'        => $paid,

            ':amount'      => $amount,

            ':has_car'     => $hasCar,

            ':arrival_dt'  => $arrivalDT,

            ':departure_dt'=> $departureDT,

            ':total_charge'=> $totalCharge,

            ':code'        => $registrationCode,

        ]);

        if ($stmt->rowCount() === 0) {

            error_log("[edit_prenotati.php] UPDATE matched 0 rows for code={$registrationCode}");

        }

    } catch (PDOException $e) {

        error_log("[edit_prenotati.php] UPDATE failed: " . $e->getMessage());

        http_response_code(500);

        exit('Errore durante l\'aggiornamento. Contatta l\'amministratore.');

    }



    unset($_SESSION['edit_prenotati_code']);

    header('Location: prenotati_interfaccia.php');

    exit();

}



// ============================================================

//  DISPLAY path

// ============================================================



if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (

        empty($_POST['csrf_token'])    ||

        empty($_SESSION['csrf_token']) ||

        !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])

    ) {

        http_response_code(403);

        exit('CSRF token non valido.');

    }

    $registrationCode = trim((string)($_POST['registration_code'] ?? ''));

    if ($registrationCode !== '') $_SESSION['edit_prenotati_code'] = $registrationCode;

} else {

    $registrationCode = $_SESSION['edit_prenotati_code'] ?? '';

}



if ($registrationCode === '' || strlen($registrationCode) > 50) {

    header('Location: prenotati_interfaccia.php');

    exit();

}



try {

    $stmt = $pdo->prepare(

        "SELECT * FROM `prenotazioni`

         WHERE `Registration Code` = :code AND `Active` = 'Y'

         LIMIT 1"

    );

    $stmt->execute([':code' => $registrationCode]);

    $clientData = $stmt->fetch();

} catch (PDOException $e) {

    error_log("[edit_prenotati.php] Fetch failed: " . $e->getMessage());

    exit('Errore durante il caricamento dei dati.');

}



if (!$clientData) {

    header('Location: prenotati_interfaccia.php?error=not_found');

    exit();

}



$arrivalDisplay   = formatItalianDT($clientData['Arrival DateTime']   ?? null);

$departureDisplay = formatItalianDT($clientData['Departure DateTime'] ?? null);



$isPaid   = ($clientData['Paid']    ?? '') === 'Y';

$isHasCar = ($clientData['Has Car'] ?? '') === 'Y';

// Prefill the lock box from the saved row. Without this the box would show unchecked and

// the next save would silently unlock the reservation.

$isPitchLocked = ($clientData['Pitch Locked'] ?? 'N') === 'Y';

$hasPitch      = trim((string)($clientData['Piazzola'] ?? '')) !== '';



$csrf     = h($_SESSION['csrf_token']);

$errorMsg = '';

if (isset($_GET['error']) && $_GET['error'] === 'name_required') {

    $errorMsg = 'Il campo Nominativo è obbligatorio.';

}

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Modifica prenotati</title>

    <link rel="stylesheet" href="../css/edit_prenotati.css?v=4.2">

</head>

<body>



    <h1>Modifica prenotati</h1>



    <?php if ($errorMsg !== ''): ?>

        <p class="error-msg"><?= h($errorMsg) ?></p>

    <?php endif; ?>



    <form id="editForm_prenotati" action="edit_prenotati.php" method="post">

        <input type="hidden" name="form_action"       value="update">

        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

        <input type="hidden" name="registration_code" value="<?= h((string)($clientData['Registration Code'] ?? '')) ?>">
        
        <input type="hidden" id="recordTimestamp" value="<?= h((string)($clientData['Timestamp'] ?? '')) ?>">



        <div class="form-section">



            <!-- Registration code — display only -->

            <input type="text" id="registrationCode" readonly

                   class="readonly-code"

                   value="<?= h((string)($clientData['Registration Code'] ?? '')) ?>">



            <label for="name">Nominativo:</label>

            <input type="text" id="name" name="name" required maxlength="100"

                   value="<?= h((string)($clientData['Name'] ?? '')) ?>">



            <label for="category">Categoria:</label>

            <select id="category" name="category">

                <option value="Camper/Van" <?= trim($clientData['Category'] ?? '') === 'Camper/Van' ? 'selected' : '' ?>>Camper/Van</option>

                <option value="Caravan"   <?= trim($clientData['Category'] ?? '') === 'Caravan'   ? 'selected' : '' ?>>Caravan</option>

            </select>



            <label for="quanti">Quanti?:</label>

            <select id="quanti" name="quanti">

                <?php

                $quantiVal = (int)($clientData['Quanti'] ?? 1);

                for ($i = 1; $i <= 4; $i++) {

                    $sel = ($i === $quantiVal) ? ' selected' : '';

                    echo "<option value=\"{$i}\"{$sel}>{$i}</option>";

                }

                ?>

            </select>



            <label for="lunghezza">Lunghezza (m):</label>

            <input type="number" id="lunghezza" name="lunghezza"

                   min="0" max="25" step="0.1"

                   value="<?= h((string)($clientData['Lunghezza'] ?? '')) ?>">



            <label for="telefono">Telefono:</label>

            <input type="text" id="telefono" name="telefono" maxlength="20" inputmode="numeric"

                   value="<?= h((string)($clientData['Telefono'] ?? '')) ?>">



            <label for="mail">E-mail:</label>

            <input type="email" id="mail" name="mail" maxlength="255"

                   value="<?= h((string)($clientData['Mail'] ?? '')) ?>">



            <label for="nationality">Nazionalità:</label>

            <input type="text" id="nationality" name="nationality" maxlength="100"

                   value="<?= h((string)($clientData['Nationality'] ?? '')) ?>">



            <label for="plate">Targa:</label>

            <input type="text" id="plate" name="plate" maxlength="20"

                   value="<?= h((string)($clientData['Plate'] ?? '')) ?>">



            <label for="piazzola">Piazzola:</label>

            <select id="piazzola" name="piazzola">

                <?php

                $piazzolaVal = trim((string)($clientData['Piazzola'] ?? ''));

                echo '<option value=""' . (empty($piazzolaVal) ? ' selected' : '') . '>-</option>';

                for ($i = 1; $i <= 49; $i++) {

                    $selected = ((string)$i === $piazzolaVal) ? ' selected' : '';

                    echo "<option value=\"{$i}\"{$selected}>{$i}</option>";

                }

                ?>

            </select>



            <label for="corrente">Corrente:</label>

            <select id="corrente" name="corrente">

                <?php

                $corr = (string)($clientData['Corrente'] ?? '');

                $correnteOptions = [

                    ''   => '-',

                    '4'  => '4 - 900W - 0€',

                    '7'  => '7 - 1.61Kw - 5€',

                    '10' => '10 - 2.3Kw - 10€',

                ];

                foreach ($correnteOptions as $val => $label) {

                    $sel = ((string)$val === $corr) ? ' selected' : '';

                    echo '<option value="' . h((string)$val) . '"' . $sel . '>' . h($label) . '</option>';

                }

                ?>

            </select>



        </div><!-- /.form-section (upper fields) -->



        <!-- Notes -->

        <div class="form-section">

            <label for="notes">Note:</label>

            <textarea id="notes" name="notes" rows="4"

                      class="notes-box" maxlength="200"><?= h((string)($clientData['Notes'] ?? '')) ?></textarea>

        </div>



        <!-- Checkboxes row -->

        <div class="checkboxes-container">



            <div class="form-section">

                <label for="paid">Ha già pagato?</label>

                <input type="checkbox" id="paid" name="paid" <?= $isPaid ? 'checked' : '' ?>>

            </div>



            <div class="form-section" id="amountSection" <?= $isPaid ? '' : 'hidden' ?>>

                <label for="amount">Ammontare pagato</label>

                <input type="number" id="amount" name="amount"

                       list="amountSuggestions"

                       value="<?= h((string)($clientData['Amount'] ?? '')) ?>"

                       min="0" step="0.5" placeholder="Importo pagato"

                       <?= $isPaid ? '' : 'disabled' ?>>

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

                <label for="hasCar" class="hasCarlabel">Cliente con auto:</label>

                <input type="checkbox" id="hasCar" name="hasCar" <?= $isHasCar ? 'checked' : '' ?>>

            </div>



            <!-- Pitch lock: the engine never moves this reservation off its pitch.

                 Disabled while no pitch is chosen (js/pitch_lock.js keeps it in sync). -->

            <div class="form-section">

                <label for="pitchLocked" title="Il motore di assegnazione non sposterà questa prenotazione">Non spostare da questa piazzola:</label>

                <input type="checkbox" id="pitchLocked" name="pitchLocked"

                       <?= $isPitchLocked ? 'checked' : '' ?> <?= $hasPitch ? '' : 'disabled' ?>>

            </div>



        </div><!-- /.checkboxes-container -->



        <!-- Backdrop inside the form, same as original -->

        <div id="datePickerBackdrop" hidden></div>



        <!-- Date / time — side by side -->

        <div class="form-section date-time-section">



            <div class="date-time-container">

                <label for="arrivalDateTime">Arrival Date and Time:</label>

                <input type="text" id="arrivalDateTime" name="arrivalDateTime"

                       value="<?= h($arrivalDisplay) ?>"

                       class="date-time-input" readonly>

            </div>



            <div class="date-time-container">

                <label for="departureDateTime">Departure Date and Time:</label>

                <input type="text" id="departureDateTime" name="departureDateTime"

                       value="<?= h($departureDisplay) ?>"

                       class="date-time-input" readonly>

            </div>



        </div>



        <!-- Total charge -->

        <div class="form-section">

            <label for="totalCharge">Total Charge (€):</label>

            <input type="text" id="totalCharge" name="totalCharge"

                   value="<?= h((string)($clientData['Total Charge'] ?? '')) ?>"

                   readonly>

        </div>



        <button type="submit">Modifica prenotazione</button>



    </form>



    <!-- Date picker panel — outside the form -->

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



    <script src="../js/edit_prenotati.js?v=4.2.2" defer></script>
    <script src="../js/billing.js?v=4.2.2" defer></script>

    <script src="../js/pitch_lock.js?v=4.1" defer></script>



</body>

</html>