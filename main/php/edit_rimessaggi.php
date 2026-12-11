<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';

require dirname(__DIR__, 2) . '/app/includes/db.php';



// ============================================================

//  edit_rimessaggi.php — Edit / Update a row in `rimessaggi`

//  Location : main/php/edit_rimessaggi.php

//  Version  : 4.1

//

//  Two modes (distinguished by POST['form_action']):

//    • 'update' → validate inputs, UPDATE rimessaggi, redirect

//    • anything else → load row, render the edit form

//

//  Differences from edit_stanziali.php:

//    • Table: `rimessaggi` (PK id_rimessaggio)

//    • No `Chiavetta` column (same as stanziali)

//    • Redirects to rimessaggi_interfaccia.php

//    • Session key: 'edit_rimessaggi_code'

//

//  Security:

//    • bootstrap.php: headers, session, CSRF, h()

//    • db.php: PDO with ATTR_EMULATE_PREPARES = false

//    • CSP-compliant: zero inline event handlers, zero inline styles

//    • CSRF via hash_equals()

//    • Whitelist validation on enums, ranges on integers

//    • el.hidden for show/hide (not element.style.display)

// ============================================================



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

        header('Location: rimessaggi_interfaccia.php?error=invalid_code');

        exit();

    }



    // Category — whitelist

    $allowedCategories = ['Camper/Van', 'Caravan'];

    $category = trim((string)($_POST['category'] ?? ''));

    if (!in_array($category, $allowedCategories, true)) $category = 'Camper/Van';



    // Corrente — whitelist (INT column; no string values)

    $allowedCorrente = [4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16];

    $corrente = null;

    if (isset($_POST['corrente']) && is_numeric($_POST['corrente'])) {

        $cv = (int)$_POST['corrente'];

        if (in_array($cv, $allowedCorrente, true)) $corrente = $cv;

    }



    // Piazzola — integer 1-49

    $piazzola = null;

    if (!empty($_POST['piazzola']) && is_numeric($_POST['piazzola'])) {

        $pv = (int)$_POST['piazzola'];

        if ($pv >= 1 && $pv <= 49) $piazzola = $pv;

    }



    // Free-text fields (capped to column lengths)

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

        $_SESSION['edit_rimessaggi_code'] = $registrationCode;

        header('Location: edit_rimessaggi.php?error=name_required');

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



    $totalCharge = null;

    if (isset($_POST['totalCharge']) && is_numeric($_POST['totalCharge'])) {

        $tc = round((float)$_POST['totalCharge'], 2);

        if ($tc >= 0) $totalCharge = $tc;

    }



    try {

        $stmt = $pdo->prepare(

            "UPDATE `rimessaggi` SET

                `Name`               = :name,

                `Nationality`        = :nationality,

                `Telefono`           = :telefono,

                `Mail`               = :mail,

                `Category`           = :category,

                `Plate`              = :plate,

                `Piazzola`           = :piazzola,

                `Corrente`           = :corrente,

                `Notes`              = :notes,

                `Paid`               = :paid,

                `Amount`             = :amount,

                `PaidInAdvance`      = :paid_in_advance,

                `AmountAdvance`      = :amount_advance,

                `Has Car`            = :has_car,

                `Arrival DateTime`   = :arrival_dt,

                `Departure DateTime` = :departure_dt,

                `Total Charge`       = :total_charge

             WHERE `Registration Code` = :code

               AND `Active`            = 'Y'

             LIMIT 1"

        );

        $stmt->execute([

            ':name'            => $name,

            ':nationality'     => $nationality !== '' ? $nationality : null,

            ':telefono'        => $telefono,

            ':mail'            => $mail,

            ':category'        => $category,

            ':plate'           => $plate !== '' ? $plate : null,

            ':piazzola'        => $piazzola,

            ':corrente'        => $corrente,

            ':notes'           => $notes !== '' ? $notes : null,

            ':paid'            => $paid,

            ':amount'          => $amount,

            ':paid_in_advance' => $paidInAdvance,

            ':amount_advance'  => $amountAdvance,

            ':has_car'         => $hasCar,

            ':arrival_dt'      => $arrivalDT,

            ':departure_dt'    => $departureDT,

            ':total_charge'    => $totalCharge,

            ':code'            => $registrationCode,

        ]);

        if ($stmt->rowCount() === 0) {

            error_log("[edit_rimessaggi.php] UPDATE matched 0 rows for code={$registrationCode}");

        }

    } catch (PDOException $e) {

        error_log("[edit_rimessaggi.php] UPDATE failed: " . $e->getMessage());

        http_response_code(500);

        exit('Errore durante l\'aggiornamento. Contatta l\'amministratore.');

    }



    unset($_SESSION['edit_rimessaggi_code']);

    header('Location: rimessaggi_interfaccia.php');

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

    if ($registrationCode !== '') $_SESSION['edit_rimessaggi_code'] = $registrationCode;

} else {

    $registrationCode = $_SESSION['edit_rimessaggi_code'] ?? '';

}



if ($registrationCode === '' || strlen($registrationCode) > 50) {

    header('Location: rimessaggi_interfaccia.php');

    exit();

}



try {

    $stmt = $pdo->prepare(

        "SELECT * FROM `rimessaggi`

         WHERE `Registration Code` = :code AND `Active` = 'Y'

         "

    );

    $stmt->execute([':code' => $registrationCode]);

    $clientData = $stmt->fetch();

} catch (PDOException $e) {

    error_log("[edit_rimessaggi.php] Fetch failed: " . $e->getMessage());

    exit('Errore durante il caricamento dei dati.');

}



if (!$clientData) {

    header('Location: rimessaggi_interfaccia.php?error=not_found');

    exit();

}



$arrivalDisplay   = formatItalianDT($clientData['Arrival DateTime']   ?? null);

$departureDisplay = formatItalianDT($clientData['Departure DateTime'] ?? null);



$isPaid          = ($clientData['Paid']          ?? '') === 'Y';

$isPaidInAdvance = ($clientData['PaidInAdvance'] ?? '') === 'Y';

$isHasCar        = ($clientData['Has Car']       ?? '') === 'Y';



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

    <title>Modifica rimessaggi</title>

    <link rel="stylesheet" href="../css/edit_rimessaggi.css?v=4.2">

</head>

<body>



    <h1>Modifica rimessaggi</h1>



    <?php if ($errorMsg !== ''): ?>

        <p class="error-msg"><?= h($errorMsg) ?></p>

    <?php endif; ?>



    <form id="editFormRimessaggi" action="edit_rimessaggi.php" method="post">

        <input type="hidden" name="form_action"       value="update">

        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

        <input type="hidden" name="registration_code" value="<?= h((string)($clientData['Registration Code'] ?? '')) ?>">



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



            <!-- No Chiavetta — rimessaggi table does not have this column -->



            <label for="corrente">Corrente:</label>

            <select id="corrente" name="corrente">

                <?php

                $corr = (string)($clientData['Corrente'] ?? '');

                $correnteOptions = [

                    ''    => '-',

                    '4'   => '4 - 900W - 0€',

                    '7'   => '7 - 1.61Kw - 6€',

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

                    <option value="18.00">

                    <option value="36.00">

                    <option value="54.00">

                    <option value="69.00">

                    <option value="84.00">

                    <option value="99.00">

                    <option value="114.00">

                    <option value="129.00">

                    <option value="144.00">

                </datalist>

            </div>



            <div class="form-section">

                <label for="hasCar" class="hasCarlabel">Cliente con auto:</label>

                <input type="checkbox" id="hasCar" name="hasCar" <?= $isHasCar ? 'checked' : '' ?>>

            </div>



        </div><!-- /.checkboxes-container -->



        <!-- Paid in advance -->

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

                       value="<?= h((string)($clientData['AmountAdvance'] ?? '')) ?>"

                       min="0" step="0.5" placeholder="Importo pagato in anticipo in area"

                       <?= $isPaidInAdvance ? '' : 'disabled' ?>>

                <datalist id="amountAdvanceSuggestions">

                    <option value="18.00">

                    <option value="36.00">

                    <option value="54.00">

                    <option value="69.00">

                    <option value="84.00">

                    <option value="99.00">

                    <option value="114.00">

                    <option value="129.00">

                    <option value="144.00">

                </datalist>

            </div>



        </div><!-- /.checkbox-container -->



        <!-- Backdrop inside the form, same as edit.php pattern -->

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



        <button type="submit">Modifica il rimessaggio</button>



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



    <script src="../js/edit_rimessaggi.js?v=4.1" defer></script>
    <script src="../js/billing.js?v=4.2.2" defer></script>



</body>

</html>