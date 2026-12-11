<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';

require dirname(__DIR__, 2) . '/app/includes/db.php';



// ============================================================

//  prenotati_interfaccia.php — Reservations dashboard

//  Location : main/php/prenotati_interfaccia.php

//  Version  : 4.1

//

//  Dispatcher: routes POST form_action to action includes.

//  All action files call exit() after finishing.

//

//  Routes:

//    form_action = 'delete'    → app/actions/delete_prenotati.php

//    form_action = 'duplicate' → app/actions/duplicate_prenotati.php

// ============================================================



// ── Action dispatcher ────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_action'])) {



    // ── CSRF gate (shared by all dispatcher routes) ─────

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {

        header('Location: prenotati_interfaccia.php?error=csrf');

        exit();

    }



    if ($_POST['form_action'] === 'delete') {

        require dirname(__DIR__, 2) . '/app/actions/delete_prenotati.php';

    }



    if ($_POST['form_action'] === 'duplicate') {

        require dirname(__DIR__, 2) . '/app/actions/duplicate_prenotati.php';

    }

}





function isValidDate(string $date): bool

{

    $d = DateTime::createFromFormat('Y-m-d', $date);

    return $d && $d->format('Y-m-d') === $date;

}



const BATCH_SIZE = 20;



// ── SQL WHERE builder (search + today filter) ─────────────

// Returns [$whereClause, $bindings].

// $bindings uses named placeholders; offset/limit are bound separately.

function buildSearchConditions(array $params): array

{

    $where    = ["`Active` = 'Y'"];

    $bindings = [];



    $searchBy = $params['searchBy'] ?? '';

    $search   = trim($params['search'] ?? '');

    $today    = !empty($params['today']);



    if ($today) {

        // Filter by registration/creation date (Timestamp DATE column)

        $where[] = 'DATE(`Timestamp`) = CURDATE()';

    } elseif ($search !== '' && in_array($searchBy, ['name', 'targa', 'reservation', 'arrival'], true)) {



        switch ($searchBy) {

            case 'name':

                $where[]             = '`Name` LIKE :search';

                $bindings[':search'] = '%' . addcslashes($search, '%_\\') . '%';

                break;



            case 'targa':

                $normalized          = str_replace(['-', ' '], '', $search);

                $where[]             = "REPLACE(REPLACE(`Plate`, '-', ''), ' ', '') LIKE :search";

                $bindings[':search'] = '%' . addcslashes($normalized, '%_\\') . '%';

                break;



            case 'reservation':

                $where[]             = '`Registration Code` LIKE :search';

                $bindings[':search'] = '%' . addcslashes($search, '%_\\') . '%';

                break;



            case 'arrival':

                if (str_contains($search, '_to_')) {

                    [$start, $end] = explode('_to_', $search, 2);

                    if (isValidDate($start) && isValidDate($end)) {

                        $where[]          = 'DATE(`Arrival DateTime`) BETWEEN :start AND :end';

                        $bindings[':start'] = $start;

                        $bindings[':end']   = $end;

                    }

                } else {

                    if (isValidDate($search)) {

                        $where[]           = 'DATE(`Arrival DateTime`) = :date';

                        $bindings[':date'] = $search;

                    }

                }

                break;

        }

    }



    return [implode(' AND ', $where), $bindings];

}



// ── Row renderer — used by both AJAX and full-page paths ──

//

//  data-name  and data-plate are added to the delete form so that

//  the JS delete-confirmation modal can display the guest's details

//  without any extra fetch.  Both attributes are HTML-escaped here.

function renderRow(array $row, int $rowNum): string

{

    $arrivalDisplay = $departureDisplay = '';



    if (!empty($row['Arrival DateTime'])) {

        $dt = new DateTime($row['Arrival DateTime']);

        $arrivalDisplay = $dt->format('d/m/Y H:i');

    }

    if (!empty($row['Departure DateTime'])) {

        $dt = new DateTime($row['Departure DateTime']);

        $departureDisplay = $dt->format('d/m/Y H:i');

    }



    $hasCar   = ($row['Has Car']      ?? '') === 'Y';

    $amount   = is_numeric($row['Amount']       ?? null) ? (float)$row['Amount']       : 0.0;

    $totalChg = is_numeric($row['Total Charge'] ?? null) ? (float)$row['Total Charge'] : 0.0;



    $daPagare  = ($amount > 0) ? '' : ($totalChg > 0 ? '€' . number_format($totalChg, 2, '.', '') : '');

    $giaPagato = ($amount > 0) ? '€' . number_format($amount, 2, '.', '') : '';



    $regCode = h((string)($row['Registration Code'] ?? ''));

    $csrf    = h((string)($_SESSION['csrf_token']));



    // Escape name and plate once — reused in data attributes and cells

    $nameEsc  = h((string)($row['Name']  ?? ''));

    $plateEsc = h((string)($row['Plate'] ?? ''));



    $html  = '<tr>';

    $html .= '<td>' . $rowNum . '</td>';

    $html .= '<td>' . $regCode . '</td>';

    $html .= '<td>' . h((string)($row['Quanti']    ?? '')) . '</td>';

    $html .= '<td>' . h((string)($row['Lunghezza'] ?? '')) . '</td>';

    $html .= '<td>' . h((string)($row['Category']  ?? '')) . '</td>';

    $html .= '<td>' . $nameEsc  . '</td>';

    $html .= '<td>' . $plateEsc . '</td>';

    $html .= '<td>' . h($arrivalDisplay)   . '</td>';

    $html .= '<td>' . h($departureDisplay) . '</td>';

    $html .= '<td>' . h((string)($row['Piazzola']  ?? '')) . '</td>';

    $html .= '<td>' . h((string)($row['Corrente']  ?? '')) . '</td>';



    // Note / Auto — col 11

    $html .= '<td>';

    if ($hasCar) {

        $html .= '<button class="auto-btn" aria-label="Auto presente">Auto</button>';

    }

    if (!empty($row['Notes'])) {

        $html .= '<button class="leggi-btn" data-notes="' . h((string)$row['Notes']) . '">Leggi</button>';

    }

    $html .= '</td>';



    $html .= '<td>' . h($daPagare)  . '</td>';

    $html .= '<td>' . h($giaPagato) . '</td>';  



    // Fai entrare — col 14

    $html .= '<td>';

    $html .= '<form class="form-entrare" method="POST" action="fai_entrare.php">';

    $html .= '<input type="hidden" name="registration_code" value="' . $regCode . '">';

    $html .= '<input type="hidden" name="csrf_token"        value="' . $csrf . '">';

    $html .= '<button type="submit" class="fai-entrare-btn">Fai entrare</button>';

    $html .= '</form>';

    $html .= '</td>';



    // Azioni — col 15

    // data-name and data-plate are read by JS to populate the delete modal.

    $html .= '<td>';

    $html .= '<form class="form-edit-prenotazione" method="POST" action="edit_prenotati.php">';

    $html .= '<input type="hidden" name="registration_code" value="' . $regCode . '">';

    $html .= '<input type="hidden" name="csrf_token"        value="' . $csrf . '">';

    $html .= '<button type="submit" class="edit-btn">Modifica</button>';

    $html .= '</form>';

    $html .= '<form class="form-delete" method="POST" action="prenotati_interfaccia.php"'

           . ' data-name="'  . $nameEsc  . '"'

           . ' data-plate="' . $plateEsc . '">';

    $html .= '<input type="hidden" name="form_action"       value="delete">';

    $html .= '<input type="hidden" name="registration_code" value="' . $regCode . '">';

    $html .= '<input type="hidden" name="csrf_token"        value="' . $csrf . '">';

    $html .= '<button type="submit" class="delete-btn">Elimina</button>';

    $html .= '</form>';

    $html .= '<form class="form-duplicate" method="POST" action="prenotati_interfaccia.php">';

    $html .= '<input type="hidden" name="form_action"       value="duplicate">';

    $html .= '<input type="hidden" name="registration_code" value="' . $regCode . '">';

    $html .= '<input type="hidden" name="csrf_token"        value="' . $csrf . '">';

    $html .= '<button type="submit" class="duplicate-btn">Duplica</button>';

    $html .= '</form>';

    $html .= '</td>';



    $html .= '</tr>';

    return $html;

}



// ============================================================

//  AJAX path — returns bare <tr> rows, exits immediately

// ============================================================

if (($_GET['ajax'] ?? '') === '1') {



    header('Content-Type: text/html; charset=utf-8');



    $offset = max(0,   (int)($_GET['offset'] ?? 0));

    $limit  = min(100, max(1, (int)($_GET['limit'] ?? BATCH_SIZE)));



    [$whereClause, $bindings] = buildSearchConditions($_GET);



    $sql = "SELECT *

            FROM   `prenotazioni`

            WHERE  {$whereClause}

            ORDER  BY `Arrival DateTime` ASC

            LIMIT  :limit OFFSET :offset";



    try {

        $stmt = $pdo->prepare($sql);

        foreach ($bindings as $key => $value) {

            $stmt->bindValue($key, $value, PDO::PARAM_STR);

        }

        $stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);

        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

        $stmt->execute();

        $rows = $stmt->fetchAll();

    } catch (PDOException $e) {

        error_log("[prenotati_interfaccia.php] AJAX query failed: " . $e->getMessage());

        http_response_code(500);

        exit();

    }



    if (empty($rows)) {

        exit();

    }



    foreach ($rows as $i => $row) {

        echo renderRow($row, $offset + $i + 1);

    }

    exit();

}



// ============================================================

//  Full-page path — fetch first batch and render HTML

// ============================================================

try {

    $stmt = $pdo->prepare(

        "SELECT *

         FROM   `prenotazioni`

         WHERE  `Active` = 'Y'

         ORDER  BY `Arrival DateTime` ASC

         LIMIT  :limit"

    );

    $stmt->bindValue(':limit', BATCH_SIZE, PDO::PARAM_INT);

    $stmt->execute();

    $initialRows = $stmt->fetchAll();

} catch (PDOException $e) {

    error_log("[prenotati_interfaccia.php] Query failed: " . $e->getMessage());

    $initialRows = [];

}



$csrf = h($_SESSION['csrf_token']);

?>

<!DOCTYPE html>

<html lang="it">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Area Camper Demo — Prenotazioni</title>

    <link rel="stylesheet" href="../css/prenotati_interfaccia.css?v=4.1">

</head>

<body>

<div class="dashboard-container">



<div class="title-row">

    <h1>Area Camper Demo &nbsp;|&nbsp; Prenotazioni</h1>

    <button class="navigation-btn blocco-date" data-href="bUI.php">Blocco date</button>

</div>



    <!-- ── Navigation ──────────────────────────────────────── -->

    <!--

        No onclick attributes — JS binds via data-href.

    -->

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

        <button class="navigation-btn nuovo-stanziale"     data-href="stanziali_new.php">Nuovo stanziale</button>

        <button class="navigation-btn nuovo-rimessaggio"   data-href="rimessaggi_new.php">Nuovo rimessaggio</button>

    </div>



    <!-- ── Search bar ──────────────────────────────────────── -->

    <!--

        Inputs start hidden via .js-hidden — no inline styles.

        Search toggles bound via data-search-toggle (JS).

        Date options (arrivoOptions) toggled via #arrivoButton (JS).

    -->

    <div class="search-bar">

        <input type="search" id="nameSearchInput"               class="js-hidden" placeholder="RICERCA NOME…">

        <input type="search" id="targaSearchInput"              class="js-hidden" placeholder="RICERCA TARGA…">

        <input type="search" id="codicePrenotazioneSearchInput" class="js-hidden" placeholder="RICERCA CODICE PRENOTAZIONE…">



        <div id="singleDateWrapper" class="js-hidden date-search-row">

            <input type="date" id="arrivalDateSearchInput">

            <button type="button" id="cercaSingolo">Cerca</button>

        </div>



        <div id="dateRangePicker" class="js-hidden date-search-row">

            <span>Dal:</span>

            <input type="date" id="startDate">

            <span>al:</span>

            <input type="date" id="endDate">

            <button type="button" id="cerca">Cerca</button>

        </div>

    </div>



    <!-- ── Arrival date options pop-over ───────────────────── -->

    <div id="arrivoOptions" class="hovering-window js-hidden" role="menu">

        <button type="button" id="exactDayBtn">Giorno esatto</button>

        <button type="button" id="rangeBtn">Da _ a _</button>

    </div>



    <!-- ── Notes modal ─────────────────────────────────────── -->

    <div id="notesModal" class="modal js-hidden" role="dialog" aria-modal="true">

        <div class="modal-content">

            <span class="close" aria-label="Chiudi">&times;</span>

            <p id="notesContent"></p>

        </div>

    </div>



    <!-- ── Delete confirmation modal ───────────────────────────

         Populated and shown by JS when the user clicks Elimina.

         JS reads data-name / data-plate from the triggering form

         and writes them into #deleteModalName / #deleteModalPlate.

         No onclick attributes — all wired in prenotati_interfaccia.js.

    ─────────────────────────────────────────────────────────── -->

    <div id="deleteConfirmModal" class="js-hidden" role="dialog" aria-modal="true"

         aria-labelledby="deleteModalHeading">

        <div class="modal-content delete-modal-content">

            <p id="deleteModalHeading">

                Conferma eliminazione prenotazione di

                <strong id="deleteModalName"></strong>

                con targa

                <strong id="deleteModalPlate"></strong>?

            </p>

            <div class="delete-modal-actions">

                <button id="deleteConfirmBtn" class="btn-delete-confirm">Elimina</button>

                <button id="deleteCancelBtn"  class="btn-delete-cancel">Annulla</button>

            </div>

        </div>

    </div>



    <!-- ── Reservations table ──────────────────────────────── -->

    <!--

        Column index map (0-based) — must stay in sync with prenotati_interfaccia.js:

          0  #                     ← today-filter trigger

          1  Codice prenotazione   ← reservationSearch

          2  Quanti

          3  Lunghezza

          4  Categoria

          5  Nominativo            ← nameSearch

          6  Targa                 ← targaSearch

          7  Arrivo                ← arrivalSearch (date)

          8  Uscita

          9  Piazzola

         10  Corrente

         11  Note / Auto

         12  Da pagare

         13  Già pagato

         14  Fai entrare

         15  Azioni



        No onclick/onsubmit anywhere.

        JS binds all interactions via addEventListener after DOMContentLoaded.

    -->

    <table class="client-table">

        <thead>

            <tr>

                <th>

                    <button class="header-button" id="todayBtn">#</button>

                </th>

                <th>

                    <button class="header-button" data-search-toggle="codicePrenotazioneSearchInput">Codice prenotazione</button>

                </th>

                <th>Quanti</th>

                <th>Lunghezza</th>

                <th>Categoria</th>

                <th>

                    <button class="header-button" data-search-toggle="nameSearchInput">Nominativo</button>

                </th>

                <th>

                    <button class="header-button" data-search-toggle="targaSearchInput">Targa</button>

                </th>

                <th>

                    <button class="header-button" id="arrivoButton">Arrivo</button>

                </th>

                <th>Uscita</th>

                <th>Piazzola</th>

                <th>Corrente</th>

                <th>Note</th>

                <th>Da pagare</th>

                <th>Già pagato</th>

                <th>Fai entrare</th>

                <th>Azioni</th>

            </tr>

        </thead>

        <tbody>

            <?php foreach ($initialRows as $i => $row): ?>

                <?= renderRow($row, $i + 1) ?>

            <?php endforeach; ?>

        </tbody>

    </table>



    <!-- Shown until JS detects an empty AJAX response -->

    <button type="button" id="loadMoreBtn" class="load-more-btn">Carica altri</button>



</div><!-- /.dashboard-container -->



<script src="../js/prenotati_interfaccia.js?v=4.1" defer></script>
<script src="../js/billing.js?v=4.2.2" defer></script>


</body>

</html>