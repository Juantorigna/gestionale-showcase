<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';

require dirname(__DIR__, 2) . '/app/includes/db.php';



// ============================================================

//  registra.php — New standalone guest registration

//  Location : main/php/registra.php

//  Version  : 4.1

//

//  Self-handling form (GET = render, POST = validate + INSERT).

//  Inserts directly into `registrati` — no source table.

//  Registration code generated server-side with random_int(),

//  collision-guarded by the DB UNIQUE index on Registration Code.

//

//  Parent includes provide:

//    • Security headers, CSP (style-src 'self'; script-src 'self')

//    • Session hardening, validation (user_id + username), rotation

//    • $_SESSION['csrf_token']

//    • $pdo (PDO, ERRMODE_EXCEPTION, no emulated prepares)

//    • GESTIONALE_ROOT constant

//    • h() helper

//

//  Security:

//    • CSRF via hash_equals()

//    • PDO prepared statements (ATTR_EMULATE_PREPARES = false)

//    • Whitelist validation on every enum/range field

//    • Length-capped free-text via mb_substr()

//    • Zero inline event handlers, zero inline styles

//    • el.hidden for show/hide (not element.style.display)

//    • Registration code: server-side random_int(), format AA123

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



/**

 * Generate a registration code in format AA123.

 * Uses random_int() for cryptographic safety.

 * DB UNIQUE index is the ultimate collision guard.

 */

function generateRegistrationCode(): string

{

    $letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    $letterPart  = $letters[random_int(0, 25)] . $letters[random_int(0, 25)] . $letters[random_int(0, 25)];

    $numberPart  = str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);

    return $letterPart . $numberPart;

}



// ============================================================

//  POST path — validate → INSERT into registrati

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



    // ── Free-text fields ──────────────────────────────────

    $name        = mb_substr(trim((string)($_POST['name']        ?? '')), 0, 100);

    $nationality = mb_substr(trim((string)($_POST['nationality'] ?? '')), 0, 100);

    $plate       = mb_substr(trim((string)($_POST['plate']       ?? '')), 0, 20);

    $notes       = mb_substr(trim((string)($_POST['notes']       ?? '')), 0, 200);



    // ── Dates ─────────────────────────────────────────────

    $arrivalDT   = parseItalianDateTime((string)($_POST['arrivalDateTime']   ?? ''));

    $departureDT = parseItalianDateTime((string)($_POST['departureDateTime'] ?? ''));



    // ── Mandatory fields ───────────────────────────────────

    $missing = [];

    if ($name === '')        $missing[] = 'name_required';

    if ($plate === '')       $missing[] = 'plate_required';

    if ($arrivalDT === null)   $missing[] = 'arrival_required';

    if ($departureDT === null) $missing[] = 'departure_required';



    if ($missing !== []) {

        header('Location: registra.php?error=' . implode(',', $missing));

        exit();

    }



    // ── Category — whitelist ──────────────────────────────

    $allowedCategories = ['Camper/Van', 'Caravan'];

    $category = trim((string)($_POST['category'] ?? ''));

    if (!in_array($category, $allowedCategories, true)) $category = 'Camper/Van';



    // ── Nationality — whitelist ───────────────────────────

    $allowedNationalities = [

        'Italia','Austria','Belgio','Bulgaria','Cipro','Croazia','Danimarca',

        'Estonia','Finlandia','Francia','Germania','Grecia','Irlanda','Islanda',

        'Lettonia','Liechtenstein','Lituania','Lussemburgo','Malta','Monaco',

        'Montenegro','Norvegia','Paesi Bassi','Polonia','Portogallo',

        'Regno Unito','Repubblica Ceca','Romania','Russia','San Marino',

        'Serbia','Slovacchia','Slovenia','Spagna','Svezia','Svizzera',

        'Ucraina','Ungheria','Vaticano',

    ];

    if (!in_array($nationality, $allowedNationalities, true)) {

        $nationality = 'Italia';

    }



    // ── Corrente — whitelist ──────────────────────────────

    $allowedCorrente = [4,5,6,7,8,9,10,11,12,13,14,15,16];

    $corrente = null;

    if (isset($_POST['corrente']) && is_numeric($_POST['corrente'])) {

        $cv = (int)$_POST['corrente'];

        if (in_array($cv, $allowedCorrente, true)) $corrente = $cv;

    }



    // ── Piazzola — integer 1–49 ───────────────────────────

    $piazzola = null;

    if (!empty($_POST['piazzola']) && is_numeric($_POST['piazzola'])) {

        $pv = (int)$_POST['piazzola'];

        if ($pv >= 1 && $pv <= 49) $piazzola = $pv;

    }



    // ── Chiavetta — integer 1–100, stored as VARCHAR(3) ────

    $chiavetta = null;

    if (!empty($_POST['chiavetta']) && is_numeric($_POST['chiavetta'])) {

        $cv2 = (int)$_POST['chiavetta'];

        if ($cv2 >= 1 && $cv2 <= 100) $chiavetta = (string)$cv2;

    }



    // ── Phone: digits only ────────────────────────────────

    $rawPhone = trim((string)($_POST['telefono'] ?? ''));

    $telefono = preg_replace('/\D/', '', $rawPhone);

    $telefono = $telefono !== '' ? mb_substr($telefono, 0, 20) : null;



    // ── Email ─────────────────────────────────────────────

    $rawMail = mb_substr(trim((string)($_POST['mail'] ?? '')), 0, 255);

    $mail    = ($rawMail !== '' && filter_var($rawMail, FILTER_VALIDATE_EMAIL)) ? $rawMail : null;



    // ── Checkboxes → ENUM ─────────────────────────────────

    $paid          = isset($_POST['paid'])          ? 'Y' : 'N';

    $hasCar        = isset($_POST['hasCar'])        ? 'Y' : 'N';

    $paidInAdvance = isset($_POST['paidInAdvance']) ? 'Y' : 'N';



    // ── Amount (only if Paid = Y) ─────────────────────────

    $amount = null;

    if ($paid === 'Y' && isset($_POST['amount']) && is_numeric($_POST['amount'])) {

        $av = round((float)$_POST['amount'], 2);

        if ($av >= 0) $amount = $av;

    }



    // ── Amount advance (only if PaidInAdvance = Y) ────────

    $amountAdvance = null;

    if ($paidInAdvance === 'Y' && isset($_POST['amountAdvance']) && is_numeric($_POST['amountAdvance'])) {

        $aav = round((float)$_POST['amountAdvance'], 2);

        if ($aav >= 0) $amountAdvance = $aav;

    }



    // ── Total charge ──────────────────────────────────────

    $totalCharge = null;

    if (isset($_POST['totalCharge']) && is_numeric($_POST['totalCharge'])) {

        $tc = round((float)$_POST['totalCharge'], 2);

        if ($tc >= 0) $totalCharge = $tc;

    }



    // ── Generate registration code server-side ────────────

    $registrationCode = generateRegistrationCode();



    // ── INSERT into registrati ─────────────────────────────

    try {

        $stmtInsert = $pdo->prepare(

            "INSERT INTO `registrati` (

                `Registration Code`,

                `Name`,

                `Nationality`,

                `Telefono`,

                `Mail`,

                `Category`,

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

                `Active`

            ) VALUES (

                :registration_code,

                :name,

                :nationality,

                :telefono,

                :mail,

                :category,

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

                'Y'

            )"

        );



        $stmtInsert->execute([

            ':registration_code' => $registrationCode,

            ':name'              => $name,

            ':nationality'       => $nationality,

            ':telefono'          => $telefono,

            ':mail'              => $mail,

            ':category'          => $category,

            ':plate'             => $plate !== '' ? $plate : null,

            ':piazzola'          => $piazzola,

            ':chiavetta'         => $chiavetta,

            ':corrente'          => $corrente,

            ':notes'             => $notes !== '' ? $notes : null,

            ':paid'              => $paid,

            ':amount'            => $amount,

            ':paid_in_advance'   => $paidInAdvance,

            ':amount_advance'    => $amountAdvance,

            ':has_car'           => $hasCar,

            ':arrival_dt'        => $arrivalDT,

            ':departure_dt'      => $departureDT,

            ':total_charge'      => $totalCharge,

        ]);



    } catch (PDOException $e) {

        // Collision on Registration Code UNIQUE index — retry once

        if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_registration_code')) {

            $registrationCode = generateRegistrationCode();

            try {

                $stmtInsert->execute([

                    ':registration_code' => $registrationCode,

                    ':name'              => $name,

                    ':nationality'       => $nationality,

                    ':telefono'          => $telefono,

                    ':mail'              => $mail,

                    ':category'          => $category,

                    ':plate'             => $plate !== '' ? $plate : null,

                    ':piazzola'          => $piazzola,

                    ':chiavetta'         => $chiavetta,

                    ':corrente'          => $corrente,

                    ':notes'             => $notes !== '' ? $notes : null,

                    ':paid'              => $paid,

                    ':amount'            => $amount,

                    ':paid_in_advance'   => $paidInAdvance,

                    ':amount_advance'    => $amountAdvance,

                    ':has_car'           => $hasCar,

                    ':arrival_dt'        => $arrivalDT,

                    ':departure_dt'      => $departureDT,

                    ':total_charge'      => $totalCharge,

                ]);

            } catch (PDOException $e2) {

                error_log('[registra.php] INSERT retry failed: ' . $e2->getMessage());

                http_response_code(500);

                exit('Errore del database. Contatta l\'amministratore.');

            }

        } else {

            error_log('[registra.php] INSERT failed: ' . $e->getMessage());

            http_response_code(500);

            exit('Errore del database. Contatta l\'amministratore.');

        }

    }



    // The guest is saved. Run the pitch-allocation and reservation-blocking engines now, so the map and the public
    // form reflect this arrival immediately. Best effort: it never fails the registration (see automation.php).
    require_once dirname(__DIR__, 2) . '/app/includes/automation.php';

    automationRunAfterChange($pdo, GESTIONALE_ROOT . DIRECTORY_SEPARATOR . 'automation.env', 'registra.php');

    header('Location: interfaccia.php');

    exit();

}



// ============================================================

//  DISPLAY path — render the empty form

// ============================================================



// Generate a code for display only (the real code is generated on POST)

$displayCode = generateRegistrationCode();



$arrivalDisplay = (new DateTime())->format('d/m/Y H:i');



$csrf     = h($_SESSION['csrf_token']);

$errorMessages = [

    'name_required'      => 'Il campo Nominativo è obbligatorio.',

    'plate_required'      => 'Il campo Targa è obbligatorio.',

    'arrival_required'    => 'La Data/Ora di arrivo è obbligatoria.',

    'departure_required'  => 'La Data/Ora di partenza è obbligatoria.',

];

$errorMsg = '';

if (isset($_GET['error'])) {

    $codes = explode(',', (string)$_GET['error']);

    $msgs  = [];

    foreach ($codes as $code) {

        if (isset($errorMessages[$code])) $msgs[] = $errorMessages[$code];

    }

    $errorMsg = implode(' ', $msgs);

}

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Nuova registrazione</title>

    <link rel="stylesheet" href="../css/registra.css?v=4.1">

</head>

<body>



    <h1>Nuova registrazione</h1>



    <?php if ($errorMsg !== ''): ?>

        <p class="error-msg"><?= h($errorMsg) ?></p>

    <?php endif; ?>



    <form id="registraForm" action="registra.php" method="post">

        <input type="hidden" name="form_action" value="confirm">

        <input type="hidden" name="csrf_token"  value="<?= $csrf ?>">



        <div class="form-section">



            <!-- Registration code — display only (real code generated server-side on submit) -->

            <input type="text" id="registrationCode" readonly

                   class="readonly-code"

                   value="<?= h($displayCode) ?>">



            <label for="name">Nominativo:</label>

            <input type="text" id="name" name="name" required maxlength="100">



            <label for="category">Categoria:</label>

            <select id="category" name="category">

                <option value="Camper/Van">Camper/Van</option>

                <option value="Caravan">Caravan</option>

            </select>



            <label for="nationality">Nazionalità:</label>

            <select id="nationality" name="nationality">

                <?php

                $nationalities = [

                    'Italia','Austria','Belgio','Bulgaria','Cipro','Croazia','Danimarca',

                    'Estonia','Finlandia','Francia','Germania','Grecia','Irlanda','Islanda',

                    'Lettonia','Liechtenstein','Lituania','Lussemburgo','Malta','Monaco',

                    'Montenegro','Norvegia','Paesi Bassi','Polonia','Portogallo',

                    'Regno Unito','Repubblica Ceca','Romania','Russia','San Marino',

                    'Serbia','Slovacchia','Slovenia','Spagna','Svezia','Svizzera',

                    'Ucraina','Ungheria','Vaticano',

                ];

                foreach ($nationalities as $nat) {

                    $sel = ($nat === 'Italia') ? ' selected' : '';

                    echo '<option value="' . h($nat) . '"' . $sel . '>' . h($nat) . '</option>';

                }

                ?>

            </select>



            <label for="plate">Targa:</label>

            <input type="text" id="plate" name="plate" required maxlength="20">



            <label for="telefono">Telefono:</label>

            <input type="tel" id="telefono" name="telefono" maxlength="20"

                   placeholder="Numero di telefono">



            <label for="mail">Email:</label>

            <input type="email" id="mail" name="mail" maxlength="255"

                   placeholder="Email">



            <label for="piazzola">Piazzola:</label>

            <select id="piazzola" name="piazzola">

                <option value="" selected>-</option>

                <?php for ($i = 1; $i <= 49; $i++): ?>

                    <option value="<?= $i ?>"><?= $i ?></option>

                <?php endfor; ?>

            </select>



            <label for="chiavetta">Chiavetta:</label>

            <select id="chiavetta" name="chiavetta">

                <option value="" selected>-</option>

                <?php for ($i = 1; $i <= 100; $i++): ?>

                    <option value="<?= $i ?>"><?= $i ?></option>

                <?php endfor; ?>

            </select>



            <label for="corrente">Corrente:</label>

            <select id="corrente" name="corrente">

                <?php

                $correnteOptions = [

                    '4'  => '4 - 900W - 0€',

                    '7'  => '7 - 1.61Kw - 5€',

                    '10' => '10 - 2.3Kw - 10€',

                    ''   => '-',

                ];

                foreach ($correnteOptions as $val => $label) {

                    echo '<option value="' . h((string)$val) . '">' . h($label) . '</option>';

                }

                ?>

            </select>



        </div><!-- /.form-section (upper fields) -->



        <!-- Notes -->

        <div class="form-section">

            <label for="notes">Note:</label>

            <textarea id="notes" name="notes" rows="4"

                      class="notes-box" maxlength="200"

                      placeholder="Inserisci eventuali note qui..."></textarea>

        </div>



        <!-- Checkboxes row -->

        <div class="checkboxes-container">



            <div class="form-section">

                <label for="paid">Ha già pagato prenotazione?</label>

                <input type="checkbox" id="paid" name="paid">

            </div>



            <div class="form-section" id="amountSection" hidden>

                <label for="amount">Ammontare pagato</label>

                <input type="number" id="amount" name="amount"

                       list="amountSuggestions"

                       min="0" step="0.5" placeholder="Importo pagato"

                       disabled>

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

                <input type="checkbox" id="hasCar" name="hasCar">

            </div>



        </div><!-- /.checkboxes-container -->



        <!-- Paid in advance -->

        <div class="checkbox-container">



            <div class="form-section">

                <label for="paidInAdvance">Pagato in anticipo in area:</label>

                <input type="checkbox" id="paidInAdvance" name="paidInAdvance">

            </div>



            <div class="form-section" id="amountAdvanceSection" hidden>

                <label for="amountAdvance">Ammontare pagato in anticipo in area</label>

                <input type="number" id="amountAdvance" name="amountAdvance"

                       list="amountAdvanceSuggestions"

                       min="0" step="0.5" placeholder="Importo pagato in anticipo in area"

                       disabled>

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



        <!-- Backdrop inside the form -->

        <div id="datePickerBackdrop" hidden></div>



        <!-- Date / time — side by side -->

        <div class="form-section date-time-section">



            <div class="date-time-container">

                <label for="arrivalDateTime">Arrival Date and Time:</label>

                <input type="text" id="arrivalDateTime" name="arrivalDateTime"

                       value="<?= h($arrivalDisplay) ?>"

                       class="date-time-input" readonly required>

            </div>



            <div class="date-time-container">

                <label for="departureDateTime">Departure Date and Time:</label>

                <input type="text" id="departureDateTime" name="departureDateTime"

                       value=""

                       class="date-time-input" readonly required>

            </div>



        </div>



        <!-- Total charge -->

        <div class="form-section">

            <label for="totalCharge">Total Charge (€):</label>

            <input type="text" id="totalCharge" name="totalCharge" readonly>

        </div>



        <button type="submit">Nuova registrazione</button>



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
    <script src="../js/registra.js?v=4.2.2" defer></script>
    

</body>

</html>