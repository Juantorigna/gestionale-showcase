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

//  CONFIRM path — validate → prenotazioni → registrati (atomic)

// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'confirm') {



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



    // ── Category — whitelist ──────────────────────────────

    $allowedCategories = ['Camper/Van', 'Caravan'];

    $category = trim((string)($_POST['category'] ?? ''));

    if (!in_array($category, $allowedCategories, true)) $category = 'Camper/Van';



    // ── Corrente — whitelist ──────────────────────────────

    $allowedCorrente = [3.5,4.0,5.0,6.0,7.0,8.0,9.0,10.0,11.0,12.0,13.0,14.0,15.0,16.0];

    $corrente = null;

    if (isset($_POST['corrente']) && is_numeric($_POST['corrente'])) {

        $cv = (float)$_POST['corrente'];

        if (in_array($cv, $allowedCorrente, true)) $corrente = $cv;

    }



    // ── Piazzola — integer 1–49 ───────────────────────────

    $piazzola = null;

    if (!empty($_POST['piazzola']) && is_numeric($_POST['piazzola'])) {

        $pv = (int)$_POST['piazzola'];

        if ($pv >= 1 && $pv <= 49) $piazzola = $pv;

    }



    // ── Chiavetta — integer 1–100

    //    (prenotazioni has no Chiavetta column; operator assigns it at check-in)

    $chiavetta = null;

    if (!empty($_POST['chiavetta']) && is_numeric($_POST['chiavetta'])) {

        $cv2 = (int)$_POST['chiavetta'];

        if ($cv2 >= 1 && $cv2 <= 100) $chiavetta = $cv2;

    }



    // ── Free-text fields ──────────────────────────────────

    $name        = mb_substr(trim((string)($_POST['name']        ?? '')), 0, 100);

    $nationality = mb_substr(trim((string)($_POST['nationality'] ?? '')), 0, 100);

    $plate       = mb_substr(trim((string)($_POST['plate']       ?? '')), 0, 20);

    $notes       = mb_substr(trim((string)($_POST['notes']       ?? '')), 0, 200);



    // ── Phone: digits only ────────────────────────────────

    $rawPhone = trim((string)($_POST['telefono'] ?? ''));

    $telefono = preg_replace('/\D/', '', $rawPhone);

    $telefono = $telefono !== '' ? mb_substr($telefono, 0, 20) : null;



    // ── Email ─────────────────────────────────────────────

    $rawMail = mb_substr(trim((string)($_POST['mail'] ?? '')), 0, 255);

    $mail    = ($rawMail !== '' && filter_var($rawMail, FILTER_VALIDATE_EMAIL)) ? $rawMail : null;



    if ($name === '') {

        $_SESSION['fai_entrare_code'] = $registrationCode;

        header('Location: fai_entrare.php?error=name_required');

        exit();

    }



    $paid          = isset($_POST['paid'])          ? 'Y' : 'N';

    $hasCar        = isset($_POST['hasCar'])        ? 'Y' : 'N';

    $paidInAdvance = isset($_POST['paidInAdvance']) ? 'Y' : 'N';



    $amount = null;

    if ($paid === 'Y' && isset($_POST['amount']) && is_numeric($_POST['amount'])) {

        $av = round((float)$_POST['amount'], 2);

        if ($av >= 0) $amount = $av;

    }



    $amountAdvance = null;

    if ($paidInAdvance === 'Y' && isset($_POST['amountAdvance']) && is_numeric($_POST['amountAdvance'])) {

        $aav = round((float)$_POST['amountAdvance'], 2);

        if ($aav >= 0) $amountAdvance = $aav;

    }



    $arrivalDT   = parseItalianDateTime((string)($_POST['arrivalDateTime']   ?? ''));

    $departureDT = parseItalianDateTime((string)($_POST['departureDateTime'] ?? ''));



    // If arrival was not supplied / invalid, default to now

    if ($arrivalDT === null) {

        $arrivalDT = (new DateTime())->format('Y-m-d H:i:s');

    }



    $totalCharge = null;

    if (isset($_POST['totalCharge']) && is_numeric($_POST['totalCharge'])) {

        $tc = round((float)$_POST['totalCharge'], 2);

        if ($tc >= 0) $totalCharge = $tc;

    }



    // ── Atomic transaction: prenotazioni → registrati ─────

    try {

        $pdo->beginTransaction();



        // Lock and fetch the active booking

        $stmtFetch = $pdo->prepare(

            "SELECT *

             FROM   `prenotazioni`

             WHERE  `Registration Code` = :code

               AND  `Active`            = 'Y'

             LIMIT  1

             FOR UPDATE"

        );

        $stmtFetch->execute([':code' => $registrationCode]);

        $booking = $stmtFetch->fetch();



        if (!$booking) {

            $pdo->rollBack();

            error_log("[fai_entrare.php] Booking not found for code={$registrationCode}");

            header('Location: prenotati_interfaccia.php?error=not_found');

            exit();

        }



        $idPrenotazione = (int)$booking['id_prenotazione'];



        // INSERT into registrati

        // Operator-edited fields take precedence; fields not on the form

        // (Quanti, Lunghezza, Caravan Confirmation, Timestamp, Data Consent,

        //  Mail Sent, Today Mail) are preserved from the booking.

        $stmtInsert = $pdo->prepare(

            "INSERT INTO `registrati` (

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

                `Chiavetta`,

                `Corrente`,

                `Notes`,

                `Paid`,

                `Amount`,

                `PaidInAdvance`,

                `AmountAdvance`,

                `Has Car`,

                `Arrival DateTime`,

                `Departure DateTime`,

                `Total Charge`,

                `Timestamp`,

                `Data Consent`,

                `Mail Sent`,

                `Today Mail`,

                `Active`

            ) VALUES (

                :registration_code,

                :name,

                :nationality,

                :telefono,

                :mail,

                :quanti,

                :category,

                :caravan_confirmation,

                :lunghezza,

                :plate,

                :piazzola,

                :chiavetta,

                :corrente,

                :notes,

                :paid,

                :amount,

                :paid_in_advance,

                :amount_advance,

                :has_car,

                :arrival_dt,

                :departure_dt,

                :total_charge,

                :timestamp,

                :data_consent,

                :mail_sent,

                :today_mail,

                'Y'

            )"

        );



        $stmtInsert->execute([

            ':registration_code'    => $booking['Registration Code'],

            ':name'                 => $name,

            ':nationality'          => $nationality !== '' ? $nationality : null,

            ':telefono'             => $telefono,

            ':mail'                 => $mail,

            ':quanti'               => $booking['Quanti'],

            ':category'             => $category,

            ':caravan_confirmation' => $booking['Caravan Confirmation'],

            ':lunghezza'            => $booking['Lunghezza'],

            ':plate'                => $plate !== '' ? $plate : null,

            ':piazzola'             => $piazzola,

            ':chiavetta'            => $chiavetta,

            ':corrente'             => $corrente,

            ':notes'                => $notes !== '' ? $notes : null,

            ':paid'                 => $paid,

            ':amount'               => $amount,

            ':paid_in_advance'      => $paidInAdvance,

            ':amount_advance'       => $amountAdvance,

            ':has_car'              => $hasCar,

            ':arrival_dt'           => $arrivalDT,

            ':departure_dt'         => $departureDT,

            ':total_charge'         => $totalCharge,

            ':timestamp'            => $booking['Timestamp'],

            ':data_consent'         => $booking['Data Consent'],

            ':mail_sent'            => $booking['Mail Sent'],

            ':today_mail'           => $booking['Today Mail'],

        ]);



        // DELETE from prenotazioni — double-keyed for safety

        $stmtDelete = $pdo->prepare(

            "DELETE FROM `prenotazioni`

             WHERE `id_prenotazione`   = :id

               AND `Registration Code` = :code"

        );

        $stmtDelete->execute([

            ':id'   => $idPrenotazione,

            ':code' => $registrationCode,

        ]);



        if ($stmtDelete->rowCount() !== 1) {

            $pdo->rollBack();

            error_log(

                "[fai_entrare.php] DELETE matched {$stmtDelete->rowCount()} rows " .

                "for id={$idPrenotazione}, code={$registrationCode}"

            );

            header('Location: prenotati_interfaccia.php?error=delete_failed');

            exit();

        }



        $pdo->commit();



    } catch (PDOException $e) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();

        }

        error_log('[fai_entrare.php] TX error: ' . $e->getMessage());

        http_response_code(500);

        exit('Errore del database durante il check-in. Contatta l\'amministratore.');

    }



    unset($_SESSION['fai_entrare_code']);

    header('Location: interfaccia.php');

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

    if ($registrationCode !== '') $_SESSION['fai_entrare_code'] = $registrationCode;

} else {

    $registrationCode = $_SESSION['fai_entrare_code'] ?? '';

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

    error_log("[fai_entrare.php] Fetch failed: " . $e->getMessage());

    exit('Errore durante il caricamento dei dati.');

}



if (!$clientData) {

    header('Location: prenotati_interfaccia.php?error=not_found');

    exit();

}



// Arrival: show booking value if present; fall back to now

$arrivalDisplay = formatItalianDT($clientData['Arrival DateTime'] ?? null);

if ($arrivalDisplay === '') {

    $arrivalDisplay = (new DateTime())->format('d/m/Y H:i');

}

$departureDisplay = formatItalianDT($clientData['Departure DateTime'] ?? null);



$isPaid          = ($clientData['Paid']    ?? '') === 'Y';

$isHasCar        = ($clientData['Has Car'] ?? '') === 'Y';

$isPaidInAdvance = false;   // prenotazioni has no PaidInAdvance column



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

    <title>Fai entrare</title>

    <link rel="stylesheet" href="../css/fai_entrare.css?v=4.2.2">

</head>

<body>



    <h1>Fai entrare</h1>



    <?php if ($errorMsg !== ''): ?>

        <p class="error-msg"><?= h($errorMsg) ?></p>

    <?php endif; ?>



    <form id="faiEntrareForm" action="fai_entrare.php" method="post">

        <input type="hidden" name="form_action"       value="confirm">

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



            <label for="chiavetta">Chiavetta:</label>

            <select id="chiavetta" name="chiavetta">

                <?php

                // prenotazioni has no Chiavetta column — operator assigns it at check-in

                echo '<option value="" selected>-</option>';

                for ($i = 1; $i <= 100; $i++) {

                    echo "<option value=\"{$i}\">{$i}</option>";

                }

                ?>

            </select>



            <label for="corrente">Corrente:</label>

            <select id="corrente" name="corrente">

                <?php

                $corr = (string)($clientData['Corrente'] ?? '');

                $correnteOptions = [

                    ''    => '-',

                    '4'   => '4 - 900W - 0€',

                    '7'   => '7 - 1.61Kw - 5€',

                    '10'  => '10 - 2.3Kw - 10€',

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

                <label for="paid">Ha già pagato con prenotazione?</label>

                <input type="checkbox" id="paid" name="paid" <?= $isPaid ? 'checked' : '' ?>>

            </div>



            <div class="form-section" id="amountSection" <?= $isPaid ? '' : 'hidden' ?>>

                <label for="amount">Ammontare pagato con prenotazione</label>

                <input type="number" id="amount" name="amount"

                       list="amountSuggestions"

                       value="<?= h((string)($clientData['Amount'] ?? '')) ?>"

                       min="0" step="0.5" placeholder="Importo pagato con prenotazione"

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



        </div><!-- /.checkboxes-container -->



        <!-- Paid in advance (new at check-in — not present in prenotazioni) -->

        <div class="checkbox-container">



            <div class="form-section">

                <label for="paidInAdvance">Pagato in anticipo in area:</label>

                <input type="checkbox" id="paidInAdvance" name="paidInAdvance"

                       <?= $isPaidInAdvance ? 'checked' : '' ?>>

            </div>



            <div class="form-section" id="amountAdvanceSection" <?= $isPaidInAdvance ? '' : 'hidden' ?>>

                <label for="amountAdvance">Ammontare pagato in anticipo in area</label>

                <input type="number" id="amountAdvance" name="amountAdvance"

                       list="amountAdvanceSuggestions"

                       value=""

                       min="0" step="0.5" placeholder="Importo pagato in anticipo in area"

                       <?= $isPaidInAdvance ? '' : 'disabled' ?>>

                <datalist id="amountAdvanceSuggestions">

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



        </div><!-- /.checkbox-container -->



        <!-- Backdrop inside the form (same position as edit.php) -->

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



        <button type="submit">Fai entrare</button>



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



    <script src="../js/fai_entrare.js?v=4.2.2" defer></script>
    <script src="../js/billing.js?v=4.2.2" defer></script>



</body>

</html>