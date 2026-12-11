<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';

require dirname(__DIR__, 2) . '/app/includes/db.php';



// ── Action dispatcher ────────────────────────────────────

// POST requests with form_action are routed to the appropriate

// include in app/actions/ before any page rendering.

// The included file calls exit(), so execution stops there.

//

// CSRF is validated here once for every dispatched action.

// JSON actions (checkout) get Content-Type + CSP headers and

// a JSON error on CSRF failure; redirect actions (delete) get

// a Location header instead.

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_action'])) {

    $action = $_POST['form_action'];

    $isJson = ($action === 'checkout');



    // Set JSON headers early for JSON actions

    if ($isJson) {

        header('Content-Type: application/json; charset=UTF-8');

        header("Content-Security-Policy: default-src 'none'");

    }



    // ── CSRF — timing-safe comparison ────────────────────

    if (

        empty($_POST['csrf_token'])    ||

        empty($_SESSION['csrf_token']) ||

        !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])

    ) {

        error_log("[interfaccia.php] CSRF mismatch ({$action}).");

        if ($isJson) {

            http_response_code(403);

            echo json_encode(

                ['success' => false, 'message' => 'Token CSRF non valido.'],

                JSON_UNESCAPED_UNICODE

            );

        } else {

            header('Location: interfaccia.php?error=csrf');

        }

        exit();

    }



    if ($action === 'delete') {

        require dirname(__DIR__, 2) . '/app/actions/delete.php';

    }

    if ($action === 'checkout') {

        require dirname(__DIR__, 2) . '/app/actions/move_to_usciti.php';

    }

}



// ============================================================

//  Fetch active guests

// ============================================================

$clients = [];

try {

    $stmt = $pdo->prepare(

        "SELECT

            `id_registrato`,

            `Registration Code`,

            `Name`,

            `Nationality`,

            `Category`,

            `Plate`,

            `Piazzola`,

            `Chiavetta`,

            `Corrente`,

            `Has Car`,

            `Notes`,

            `Paid`,

            `Amount`,

            `PaidInAdvance`,

            `AmountAdvance`,

            `Arrival DateTime`,

            `Departure DateTime`,
            `Timestamp`

         FROM `registrati`

         WHERE `Active` = 'Y'

         ORDER BY `Arrival DateTime` DESC"

    );

    $stmt->execute();

    $rows = $stmt->fetchAll();



    foreach ($rows as $row) {

        $row['arrival_display']   = '';

        $row['departure_display'] = '';



        if (!empty($row['Arrival DateTime'])) {

            $dt = new DateTime($row['Arrival DateTime']);

            $row['arrival_display'] = $dt->format('d/m/Y H:i');

        }

        if (!empty($row['Departure DateTime'])) {

            $dt = new DateTime($row['Departure DateTime']);

            $row['departure_display'] = $dt->format('d/m/Y H:i');

        }



        $row['has_car']         = ($row['Has Car']       === 'Y');

        $row['paid']            = ($row['Paid']          === 'Y');

        $row['paid_in_advance'] = ($row['PaidInAdvance'] === 'Y');



        $amount    = is_numeric($row['Amount'])        ? (float)$row['Amount']        : 0.0;

        $amountAdv = is_numeric($row['AmountAdvance']) ? (float)$row['AmountAdvance'] : 0.0;



        $row['total_paid'] =

            ($row['paid'] && $row['paid_in_advance']) ? $amount + $amountAdv  :

            ($row['paid']                             ? $amount                :

            ($row['paid_in_advance']                  ? $amountAdv            : 0.0));



        $clients[] = $row;

    }



} catch (PDOException $e) {

    error_log("[interfaccia.php] Query failed: " . $e->getMessage());

    $clients = [];

}



$csrf = h($_SESSION['csrf_token']);

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Area Camper Demo — Dashboard</title>

    <link rel="stylesheet" href="../css/interfaccia.css?v=4.1">

</head>

<body>

<div class="dashboard-container">



    <h1>Area Camper Demo &nbsp;|&nbsp; Registrati</h1>



    <!-- ── Navigation ──────────────────────────────────────── -->

    <div class="action-buttons">

        <button class="navigation-btn registrati"   data-href="interfaccia.php">Registrati</button>

        <button class="navigation-btn prenotazioni" data-href="prenotati_interfaccia.php">Prenotazioni</button>

        <button class="navigation-btn usciti"       data-href="usciti_interfaccia.php">Usciti</button>

        <button class="navigation-btn mappa"        data-href="mappa.php">Mappa</button>

        <button class="navigation-btn stanziali"    data-href="stanziali_interfaccia.php">Stanziali</button>

        <button class="navigation-btn rimessaggi"   data-href="rimessaggi_interfaccia.php">Rimessaggi</button>

    </div>



    <div class="right-aligned-buttons">

        <button class="navigation-btn nuova-registrazione" data-href="registra.php">Nuova registrazione</button>

        <button class="navigation-btn nuova-prenotazione"  data-href="prenota.php">Nuova prenotazione</button>

        <button class="navigation-btn nuovo-stanziale"     data-href="stanziali.php">Nuovo stanziale</button>

        <button class="navigation-btn nuovo-rimessaggio"   data-href="rimessaggi.php">Nuovo rimessaggio</button>

    </div>



    <!-- ── Search bar ──────────────────────────────────────── -->

    <div class="search-bar">

        <input type="search" id="nameSearchInput"        class="js-hidden" placeholder="RICERCA NOME…">

        <input type="search" id="targaSearchInput"       class="js-hidden" placeholder="RICERCA TARGA…">

        <input type="search" id="chiavettaSearchInput"   class="js-hidden" placeholder="RICERCA CHIAVETTA…">

        <input type="date"   id="arrivalDateSearchInput" class="js-hidden">

    </div>



    <!-- ── Checkout confirmation modal ─────────────────────── -->

    <div id="customConfirmModal" class="js-hidden" role="dialog" aria-modal="true" aria-labelledby="confirmationText">

        <div class="modal-content">

            <p id="confirmationText"></p>

            <div id="payment-method-checkboxes" class="js-hidden">

                <label>

                    <input type="checkbox" name="payment_method" value="CARTA">

                    Pagato CARTA <span class="asterisk js-hidden">*</span>

                </label><br>

                <label>

                    <input type="checkbox" name="payment_method" value="CONTANTI">

                    Pagato CONTANTI <span class="asterisk js-hidden">*</span>

                </label>

            </div>

            <br>

            <button id="confirmBtn">Fai uscire</button>

            <button id="cancelBtn">Annulla</button>

        </div>

    </div>



    <!-- ── Delete confirmation modal ───────────────────────── -->

    <div id="deleteConfirmModal" class="js-hidden" role="dialog" aria-modal="true" aria-labelledby="deleteConfirmText">

        <div class="modal-content">

            <p id="deleteConfirmText"></p>

            <button id="deleteConfirmBtn">Elimina</button>

            <button id="deleteCancelBtn">Annulla</button>

        </div>

    </div>



    <!-- ── Notes modal ─────────────────────────────────────── -->

    <div id="notesModal" class="modal js-hidden" role="dialog" aria-modal="true">

        <div class="modal-content">

            <span class="close" aria-label="Chiudi">&times;</span>

            <p id="notesContent"></p>

        </div>

    </div>



    <!-- ── Client table ────────────────────────────────────── -->

    <!--

        Column index map (0-based) — must stay in sync with interfaccia.js:

          0  #

          1  Categoria

          2  Nazionalità

          3  Nominativo       ← nameSearch

          4  Targa            ← targaSearch

          5  Arrivo           ← dateSearch / billing start

          6  Uscita

          7  Piazzola

          8  Chiavetta        ← chiavettaSearch

          9  Corrente         ← electric charge calc

         10  Note / Auto      ← hasCar detection (.auto-btn)

         11  Da pagare        ← written by JS updateSaldo()

         12  Già pagato       ← read & rewritten by JS updateSaldo()

         13  Fai uscire

         14  Azioni



        No onclick/onsubmit attributes anywhere.

        JS binds all interactions via addEventListener after DOMContentLoaded.

    -->

    <table class="client-table">

        <thead>

            <tr>

                <th>#</th>

                <th>Categoria</th>

                <th>Nazionalità</th>

                <th><button class="header-button" data-search-toggle="nameSearchInput">Nominativo</button></th>

                <th><button class="header-button" data-search-toggle="targaSearchInput">Targa</button></th>

                <th><button class="header-button" data-search-toggle="arrivalDateSearchInput">Arrivo</button></th>

                <th>Uscita</th>

                <th>Piazzola</th>

                <th><button class="header-button" data-search-toggle="chiavettaSearchInput">Chiavetta</button></th>

                <th>Corrente</th>

                <th>Note</th>

                <th>Da pagare</th>

                <th>Già pagato</th>

                <th>Fai uscire</th>

                <th>Azioni</th>

            </tr>

        </thead>

        <tbody>

        <?php foreach ($clients as $i => $c): ?>
        <tr data-timestamp="<?= h((string)($c['Timestamp'] ?? '')) ?>">

                <td><?= $i + 1 ?></td>

                <td><?= h((string)($c['Category']    ?? '')) ?></td>

                <td><?= h((string)($c['Nationality'] ?? '')) ?></td>

                <td><?= h((string)($c['Name']        ?? '')) ?></td>

                <td><?= h((string)($c['Plate']       ?? '')) ?></td>

                <td><?= h($c['arrival_display']) ?></td>

                <td><?= h($c['departure_display']) ?></td>

                <td><?= h((string)($c['Piazzola']    ?? '')) ?></td>

                <td><?= h((string)($c['Chiavetta']   ?? '')) ?></td>

                <td><?= h((string)($c['Corrente']    ?? '')) ?></td>



                <!-- Col 10: Note / Auto -->

                <td>

                    <?php if ($c['has_car']): ?>

                        <button class="auto-btn" aria-label="Auto presente">Auto</button>

                    <?php endif; ?>

                    <?php if (!empty($c['Notes'])): ?>

                        <button class="leggi-btn" data-notes="<?= h((string)$c['Notes']) ?>">Leggi</button>

                    <?php endif; ?>

                </td>



                <!-- Col 11: Da pagare — written by JS -->

                <td class="saldo">Calcolo…</td>



                <!-- Col 12: Già pagato — read & rewritten by JS -->

                <td><?= $c['total_paid'] > 0 ? h(number_format($c['total_paid'], 2, '.', '')) : '' ?></td>



                <!-- Col 13: Checkout — no onsubmit; JS binds submit listener -->

                <td>

                    <form class="form-uscire" method="POST">

                        <input type="hidden" name="registration_code" value="<?= h((string)($c['Registration Code'] ?? '')) ?>">

                        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

                        <button type="submit" class="fai-uscire">Fai uscire</button>

                    </form>

                </td>



                <!-- Col 14: Edit / Delete -->

                <td>

                    <form class="form-edit" method="POST" action="edit.php">

                        <input type="hidden" name="registration_code" value="<?= h((string)($c['Registration Code'] ?? '')) ?>">

                        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

                        <button type="submit" class="edit-btn">Modifica</button>

                    </form>

                    <form class="form-delete" method="POST" action="interfaccia.php">

                        <input type="hidden" name="form_action"       value="delete">

                        <input type="hidden" name="registration_code" value="<?= h((string)($c['Registration Code'] ?? '')) ?>">

                        <input type="hidden" name="csrf_token"        value="<?= $csrf ?>">

                        <button type="submit" class="delete-btn">Elimina</button>

                    </form>

                </td>

            </tr>

        <?php endforeach; ?>

        </tbody>

    </table>



</div><!-- /.dashboard-container -->



<script src="../js/interfaccia.js?v=4.2.2" defer></script>
<script src="../js/billing.js?v=4.2.2" defer></script>


</body>

</html>