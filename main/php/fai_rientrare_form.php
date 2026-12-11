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



// ── Destination map ───────────────────────────────────────

const DESTINATION_MAP = [

    'registrati' => [

        'table'    => 'registrati',

        'redirect' => 'interfaccia.php',

        'label'    => 'Registrati',

    ],

    'stanziali' => [

        'table'    => 'stanziali',

        'redirect' => 'stanziali_interfaccia.php',

        'label'    => 'Stanziali',

    ],

];



// ============================================================

//  CONFIRM path — validate → usciti → registrati|stanziali

// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'confirm') {



    // ── CSRF ──────────────────────────────────────────────

    if (

        empty($_POST['csrf_token'])    ||

        empty($_SESSION['csrf_token']) ||

        !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])

    ) {

        http_response_code(403);

        exit('CSRF token non valido.');

    }



    // ── Registration code ─────────────────────────────────

    $registrationCode = trim((string)($_POST['registration_code'] ?? ''));

    $registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

    

    if ($registrationCode === '' || strlen($registrationCode) > 50) {

        header('Location: usciti_interfaccia.php?error=invalid_code');

        exit();

    }



    // ── Destination — strict whitelist ────────────────────

    $destination = trim((string)($_POST['destination'] ?? ''));

    if (!array_key_exists($destination, DESTINATION_MAP)) {

        header('Location: usciti_interfaccia.php?error=invalid_destination');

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



    // ── Chiavetta — integer 1–100 (registrati only) ────────

    $chiavetta = null;

    if ($destination === 'registrati') {

        if (!empty($_POST['chiavetta']) && is_numeric($_POST['chiavetta'])) {

            $cv2 = (int)$_POST['chiavetta'];

            if ($cv2 >= 1 && $cv2 <= 100) $chiavetta = $cv2;

        }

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



    // ── Name is required ──────────────────────────────────

    if ($name === '') {

        // Session still holds code + destination from initial GET

        header('Location: fai_rientrare_form.php?error=name_required');

        exit();

    }



    // ── Payment fields — fresh billing (reset) ────────────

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



    // ── Dates ─────────────────────────────────────────────

    $arrivalDT   = parseItalianDateTime((string)($_POST['arrivalDateTime']   ?? ''));

    $departureDT = parseItalianDateTime((string)($_POST['departureDateTime'] ?? ''));



    // Default arrival to now if not supplied / invalid

    if ($arrivalDT === null) {

        $arrivalDT = (new DateTime())->format('Y-m-d H:i:s');

    }



    // ── Total charge ──────────────────────────────────────

    $totalCharge = null;

    if (isset($_POST['totalCharge']) && is_numeric($_POST['totalCharge'])) {

        $tc = round((float)$_POST['totalCharge'], 2);

        if ($tc >= 0) $totalCharge = $tc;

    }



    // ── Atomic transaction: usciti → destination table ────

    try {

        $pdo->beginTransaction();



        // Lock and fetch the row from usciti

        $stmtFetch = $pdo->prepare(

            "SELECT *

             FROM   `usciti`

             WHERE  `Registration Code` = :code

             LIMIT  1

             FOR UPDATE"

        );

        $stmtFetch->execute([':code' => $registrationCode]);

        $row = $stmtFetch->fetch();



        if (!$row) {

            $pdo->rollBack();

            error_log("[fai_rientrare_form.php] Record not found in usciti: {$registrationCode}");

            header('Location: usciti_interfaccia.php?error=not_found');

            exit();

        }



        $idUsciti = (int)$row['id_registrato'];



        // ── INSERT into destination table ─────────────────

        //

        //  Operator-edited fields (from form):

        //    Name, Category, Nationality, Telefono, Mail,

        //    Plate, Piazzola, Chiavetta*, Corrente, Notes,

        //    Has Car, Paid, Amount, PaidInAdvance, AmountAdvance,

        //    Arrival DateTime, Departure DateTime, Total Charge

        //

        //  Carried silently from usciti row:

        //    Quanti, Caravan Confirmation, Lunghezza,

        //    Data Consent, Mail Sent, Today Mail

        //

        //  Always fresh:

        //    Timestamp  = CURDATE()

        //    Active     = 'Y'

        //

        //  * Chiavetta only for registrati; stanziali has no such column.

        // ─────────────────────────────────────────────────



        if ($destination === 'registrati') {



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

                    CURDATE(),

                    :data_consent,

                    :mail_sent,

                    :today_mail,

                    'Y'

                )"

            );



            $stmtInsert->execute([

                ':registration_code'    => $row['Registration Code'],

                ':name'                 => $name,

                ':nationality'          => $nationality !== '' ? $nationality : null,

                ':telefono'             => $telefono,

                ':mail'                 => $mail,

                ':quanti'               => $row['Quanti'],

                ':category'             => $category,

                ':caravan_confirmation' => $row['Caravan Confirmation'],

                ':lunghezza'            => $row['Lunghezza'],

                ':plate'                => $plate !== '' ? $plate : null,

                ':piazzola'             => $piazzola,

                ':chiavetta'            => $chiavetta !== null ? (string)$chiavetta : null,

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

                ':data_consent'         => $row['Data Consent'],

                ':mail_sent'            => $row['Mail Sent'],

                ':today_mail'           => $row['Today Mail'],

            ]);



        } else {



            // stanziali — no Chiavetta column

            $stmtInsert = $pdo->prepare(

                "INSERT INTO `stanziali` (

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

                    CURDATE(),

                    :data_consent,

                    :mail_sent,

                    :today_mail,

                    'Y'

                )"

            );



            $stmtInsert->execute([

                ':registration_code'    => $row['Registration Code'],

                ':name'                 => $name,

                ':nationality'          => $nationality !== '' ? $nationality : null,

                ':telefono'             => $telefono,

                ':mail'                 => $mail,

                ':quanti'               => $row['Quanti'],

                ':category'             => $category,

                ':caravan_confirmation' => $row['Caravan Confirmation'],

                ':lunghezza'            => $row['Lunghezza'],

                ':plate'                => $plate !== '' ? $plate : null,

                ':piazzola'             => $piazzola,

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

                ':data_consent'         => $row['Data Consent'],

                ':mail_sent'            => $row['Mail Sent'],

                ':today_mail'           => $row['Today Mail'],

            ]);

        }



        // ── DELETE from usciti — double-keyed for safety ──

        $stmtDelete = $pdo->prepare(

            "DELETE FROM `usciti`

             WHERE `id_registrato`     = :id

               AND `Registration Code` = :code"

        );

        $stmtDelete->execute([

            ':id'   => $idUsciti,

            ':code' => $registrationCode,

        ]);



        if ($stmtDelete->rowCount() !== 1) {

            $pdo->rollBack();

            error_log(

                "[fai_rientrare_form.php] DELETE matched {$stmtDelete->rowCount()} rows " .

                "for id={$idUsciti}, code={$registrationCode}"

            );

            header('Location: usciti_interfaccia.php?error=delete_failed');

            exit();

        }



        $pdo->commit();



    } catch (PDOException $e) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();

        }

        error_log('[fai_rientrare_form.php] TX error: ' . $e->getMessage());

        header('Location: usciti_interfaccia.php?error=db_error');

        exit();

    }



    // ── Success: clear session keys, redirect ─────────────

    unset($_SESSION['rientrare_code'], $_SESSION['rientrare_destination']);

    header('Location: ' . DESTINATION_MAP[$destination]['redirect']);

    exit();

}



// ============================================================

//  DISPLAY path — fetch from usciti and render form

// ============================================================



// Read registration_code + destination from GET or session

// (session is the fallback on error redirects back to this page)

$registrationCode = trim((string)($_GET['registration_code'] ?? ''));

$destination      = trim((string)($_GET['destination']       ?? ''));



if ($registrationCode !== '') {

    $_SESSION['rientrare_code'] = $registrationCode;

} else {

    $registrationCode = $_SESSION['rientrare_code'] ?? '';

}



if ($destination !== '') {

    $_SESSION['rientrare_destination'] = $destination;

} else {

    $destination = $_SESSION['rientrare_destination'] ?? '';

}



// Validate both before attempting DB fetch

if ($registrationCode === '' || strlen($registrationCode) > 50) {

    header('Location: usciti_interfaccia.php');

    exit();

}



if (!array_key_exists($destination, DESTINATION_MAP)) {

    header('Location: usciti_interfaccia.php');

    exit();

}



// Fetch the usciti row

try {

    $stmt = $pdo->prepare(

        "SELECT *

         FROM   `usciti`

         WHERE  `Registration Code` = :code

         LIMIT  1"

    );

    $stmt->execute([':code' => $registrationCode]);

    $clientData = $stmt->fetch();

} catch (PDOException $e) {

    error_log("[fai_rientrare_form.php] Fetch failed: " . $e->getMessage());

    exit('Errore durante il caricamento dei dati.');

}



if (!$clientData) {

    header('Location: usciti_interfaccia.php?error=not_found');

    exit();

}



// ── Form display values ───────────────────────────────────

// Arrival: always default to now (fresh stay)

$arrivalDisplay   = (new DateTime())->format('d/m/Y H:i');

$departureDisplay = '';   // empty — operator sets it



// Payment fields: all reset (fresh billing)

$isPaid          = false;

$isPaidInAdvance = false;

$isHasCar        = ($clientData['Has Car'] ?? '') === 'Y';



// Pre-populate Chiavetta from usciti (INT) for registrati destination

$chiavettaVal = '';

if ($destination === 'registrati') {

    $raw = $clientData['Chiavetta'] ?? null;

    if ($raw !== null && is_numeric($raw)) {

        $cv = (int)$raw;

        if ($cv >= 1 && $cv <= 100) $chiavettaVal = (string)$cv;

    }

}



$destinationLabel = DESTINATION_MAP[$destination]['label'];

// Price-dependent form helpers, per destination:
//   registrati -> new tariff (7A = 5 EUR, amounts in multiples of 20)
//   stanziali  -> unchanged 18/15 cycle (7A = 6 EUR, old amount suggestions)
// The JS (fai_rientrare_form.js) then picks the exact tariff model for the
// total; these only decide what the server prints first.
$isRegistrati = ($destination === 'registrati');
$amountChoices = $isRegistrati
    ? [20, 40, 60, 80, 100, 120, 140, 160, 180]
    : [18, 36, 54, 69, 84, 99, 114, 129, 144];
$ampers7Price = $isRegistrati ? '5' : '6';



$csrf     = h($_SESSION['csrf_token']);

$errorMsg = '';

if (isset($_GET['error'])) {

    $errorMsg = match ($_GET['error']) {

        'name_required' => 'Il campo Nominativo è obbligatorio.',

        default         => '',

    };

}



// Pre-populate Corrente from usciti (INT stored as plain number)

$correnteVal = (string)($clientData['Corrente'] ?? '');

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fai rientrare — <?= h($destinationLabel) ?></title>

    <link rel="stylesheet" href="../css/fai_rientrare_form.css?v=4.1">

</head>

<body>



    <h1>Fai rientrare &nbsp;→&nbsp; <?= h($destinationLabel) ?></h1>



    <?php if ($errorMsg !== ''): ?>

        <p class="error-msg"><?= h($errorMsg) ?></p>

    <?php endif; ?>



    <form id="faiRientrareForm" action="fai_rientrare_form.php" method="post">

        <input type="hidden" name="form_action"       value="confirm">

        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

        <input type="hidden" name="registration_code" value="<?= h((string)($clientData['Registration Code'] ?? '')) ?>">

        <input type="hidden" id="destination" name="destination" value="<?= h($destination) ?>">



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



            <?php if ($destination === 'registrati'): ?>

            <label for="chiavetta">Chiavetta:</label>

            <select id="chiavetta" name="chiavetta">

                <?php

                echo '<option value=""' . ($chiavettaVal === '' ? ' selected' : '') . '>-</option>';

                for ($i = 1; $i <= 100; $i++) {

                    $selected = ((string)$i === $chiavettaVal) ? ' selected' : '';

                    echo "<option value=\"{$i}\"{$selected}>{$i}</option>";

                }

                ?>

            </select>

            <?php endif; ?>



            <label for="corrente">Corrente:</label>

            <select id="corrente" name="corrente">

                <?php

                $correnteOptions = [

                    ''    => '-',

                    '4'   => '4 - 900W - 0€',

                    '7'   => '7 - 1.61Kw - ' . $ampers7Price . '€',

                    '10'  => '10 - 2.3Kw - 10€',

                ];

                foreach ($correnteOptions as $val => $label) {

                    $sel = ((string)$val === $correnteVal) ? ' selected' : '';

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



        <!--

            Payment fields — all reset to empty for fresh billing.

            Operator can check/fill them if the guest pays at re-entry.

        -->

        <div class="checkboxes-container">



            <div class="form-section">

                <label for="paid">Ha già pagato con prenotazione?</label>

                <input type="checkbox" id="paid" name="paid">

            </div>



            <div class="form-section" id="amountSection" hidden>

                <label for="amount">Ammontare pagato con prenotazione</label>

                <input type="number" id="amount" name="amount"

                       list="amountSuggestions"

                       value=""

                       min="0" step="0.5" placeholder="Importo pagato con prenotazione"

                       disabled>

                <datalist id="amountSuggestions">

                    <?php foreach ($amountChoices as $choice): ?>
                    <option value="<?= (int)$choice ?>.00">
                    <?php endforeach; ?>

                </datalist>

            </div>



            <div class="form-section">

                <label for="hasCar" class="hasCarlabel">Cliente con auto:</label>

                <input type="checkbox" id="hasCar" name="hasCar" <?= $isHasCar ? 'checked' : '' ?>>

            </div>



        </div><!-- /.checkboxes-container -->



        <div class="checkbox-container">



            <div class="form-section">

                <label for="paidInAdvance">Pagato in anticipo in area:</label>

                <input type="checkbox" id="paidInAdvance" name="paidInAdvance">

            </div>



            <div class="form-section" id="amountAdvanceSection" hidden>

                <label for="amountAdvance">Ammontare pagato in anticipo in area</label>

                <input type="number" id="amountAdvance" name="amountAdvance"

                       list="amountAdvanceSuggestions"

                       value=""

                       min="0" step="0.5" placeholder="Importo pagato in anticipo in area"

                       disabled>

                <datalist id="amountAdvanceSuggestions">

                    <?php foreach ($amountChoices as $choice): ?>
                    <option value="<?= (int)$choice ?>.00">
                    <?php endforeach; ?>

                </datalist>

            </div>



        </div><!-- /.checkbox-container -->



        <!-- Backdrop inside the form -->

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

                   value=""

                   readonly>

        </div>



        <button type="submit">Fai rientrare</button>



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



    <script src="../js/billing.js?v=4.2.2" defer></script>
    <script src="../js/fai_rientrare_form.js?v=4.2.2" defer></script>




</body>

</html>