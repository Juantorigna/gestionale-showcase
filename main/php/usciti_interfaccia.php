<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';
require dirname(__DIR__, 2) . '/app/includes/db.php';


function isValidDate(string $date): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

const BATCH_SIZE = 20;

// ── Total Charge storage rule ─────────────────────────────
// Exits up to and including 2026-03-29 were saved by the old system:
// `Total Charge` is the FULL bill and Amount / AmountAdvance are parts of it.
// From 2026-03-30 `Total Charge` is stored net of both.
// Compared as a plain string with `Entry Timestamp` ('YYYY-MM-DD HH:MM:SS'
// sorts chronologically). Keep in sync with download_usciti.php.
const NET_CHARGE_START = '2026-03-30 00:00:00';


// ── SQL WHERE builder ─────────────────────────────────────
// Returns [$whereClause, $bindings].
function buildSearchConditions(array $params): array
{
    $where    = [];
    $bindings = [];

    $searchBy = $params['searchBy'] ?? '';
    $search   = trim($params['search'] ?? '');

    if ($search !== '' && in_array($searchBy, ['name', 'targa', 'uscita'], true)) {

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

            case 'uscita':
                // Filter by DATE(`Entry Timestamp`) — exact day or range
                if (str_contains($search, '_to_')) {
                    [$start, $end] = explode('_to_', $search, 2);
                    if (isValidDate($start) && isValidDate($end)) {
                        $where[]            = 'DATE(`Entry Timestamp`) BETWEEN :start AND :end';
                        $bindings[':start'] = $start;
                        $bindings[':end']   = $end;
                    }
                } else {
                    if (isValidDate($search)) {
                        $where[]           = 'DATE(`Entry Timestamp`) = :date';
                        $bindings[':date'] = $search;
                    }
                }
                break;
        }
    }

    $whereClause = empty($where) ? '1' : implode(' AND ', $where);
    return [$whereClause, $bindings];
}

// ── Row renderer ──────────────────────────────────────────
// Used by both AJAX and full-page paths.
// The "Fai rientrare" button only carries data-registration-code
// and data-name — no CSRF in the row HTML. The CSRF lives in the
// static rientrare modal form rendered once at full-page load.
function renderRow(array $row, int $rowNum): string
{
    $arrivalDisplay = '';
    $uscitaDisplay  = '';

    if (!empty($row['Arrival DateTime'])) {
        $dt = new DateTime($row['Arrival DateTime']);
        $arrivalDisplay = $dt->format('d/m/Y H:i');
    }
    if (!empty($row['Entry Timestamp'])) {
        $dt = new DateTime($row['Entry Timestamp']);
        $uscitaDisplay = $dt->format('d/m/Y H:i');
    }

    $hasCar  = ($row['Has Car']       ?? '') === 'Y';
    $paid    = ($row['Paid']          ?? '') === 'Y';
    $paidAdv = ($row['PaidInAdvance'] ?? '') === 'Y';

    $amount    = is_numeric($row['Amount']        ?? null) ? (float)$row['Amount']        : 0.0;
    $amountAdv = is_numeric($row['AmountAdvance'] ?? null) ? (float)$row['AmountAdvance'] : 0.0;
    $totalChg  = is_numeric($row['Total Charge']  ?? null) ? (float)$row['Total Charge']  : 0.0;

    // Pagato Stripe: online payment via Stripe
    $pagatoStripe = ($paid)    ? $amount    : 0.0;
    // Pagato in area: everything paid on site. The rule depends on how
    // Total Charge was stored (see NET_CHARGE_START above):
    //   legacy (exit <= 2026-03-29): Total Charge is the full bill and the
    //     advance is already inside it -> on site = Total Charge - Stripe.
    //   net (exit >= 2026-03-30): Total Charge is only what was due at
    //     departure -> on site = advance paid on arrival + Total Charge.
    $pagatoInArea = ((string)($row['Entry Timestamp'] ?? '') < NET_CHARGE_START)
        ? max(0.0, $totalChg - $pagatoStripe)
        : (($paidAdv) ? $amountAdv : 0.0) + $totalChg;
    // Totale: sum of the two columns above
    $totale = $pagatoInArea + $pagatoStripe;

    $pagatoInAreaStr = $pagatoInArea > 0 ? '€' . number_format($pagatoInArea, 2, '.', '') : '';
    $pagatoStripeStr = $pagatoStripe > 0 ? '€' . number_format($pagatoStripe, 2, '.', '') : '';
    $totalStr        = $totale       > 0 ? '€' . number_format($totale,       2, '.', '') : '';

    $regCode = h((string)($row['Registration Code'] ?? ''));
    $name    = h((string)($row['Name']              ?? ''));

    $html  = '<tr>';
    $html .= '<td>' . $rowNum . '</td>';
    $html .= '<td>' . h((string)($row['Category']    ?? '')) . '</td>';
    $html .= '<td>' . h((string)($row['Nationality'] ?? '')) . '</td>';
    $html .= '<td>' . $name . '</td>';
    $html .= '<td>' . h((string)($row['Plate']       ?? '')) . '</td>';
    $html .= '<td>' . h($arrivalDisplay) . '</td>';
    $html .= '<td>' . h($uscitaDisplay)  . '</td>';
    $html .= '<td>' . h((string)($row['Piazzola']    ?? '')) . '</td>';
    $html .= '<td>' . h((string)($row['Chiavetta']   ?? '')) . '</td>';
    $html .= '<td>' . h((string)($row['Corrente']    ?? '')) . '</td>';

    // Col 10: Note / Auto
    $html .= '<td>';
    if ($hasCar) {
        $html .= '<button class="auto-btn" aria-label="Auto presente">Auto</button>';
    }
    if (!empty($row['Notes'])) {
        $html .= '<button class="leggi-btn" data-notes="' . h((string)$row['Notes']) . '">Leggi</button>';
    }
    $html .= '</td>';

    $html .= '<td>' . h((string)($row['Payment Method'] ?? '')) . '</td>';
    $html .= '<td>' . h($pagatoInAreaStr) . '</td>';
    $html .= '<td>' . h($pagatoStripeStr) . '</td>';
    $html .= '<td>' . h($totalStr)        . '</td>';

    // Col 15: Fai rientrare — button stores registration code for the modal
    $html .= '<td>';
    $html .= '<button class="fai-rientrare-btn"'
           . ' data-registration-code="' . $regCode . '"'
           . ' data-name="' . $name . '">'
           . 'Fai rientrare</button>';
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
            FROM   `usciti`
            WHERE  {$whereClause}
            ORDER  BY `Entry Timestamp` DESC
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
        error_log("[usciti_interfaccia.php] AJAX query failed: " . $e->getMessage());
        http_response_code(500);
        exit();
    }

    // Empty response signals JS to hide the load-more button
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
         FROM   `usciti`
         ORDER  BY `Entry Timestamp` DESC
         LIMIT  :limit"
    );
    $stmt->bindValue(':limit', BATCH_SIZE, PDO::PARAM_INT);
    $stmt->execute();
    $initialRows = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("[usciti_interfaccia.php] Query failed: " . $e->getMessage());
    $initialRows = [];
}

?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Area Camper Demo — Usciti</title>
    <link rel="stylesheet" href="../css/usciti_interfaccia.css?v=4.1">
</head>
<body>
<div class="dashboard-container">

    <h1>Area Camper Demo &nbsp;|&nbsp; Usciti</h1>

    <!-- ── Navigation ──────────────────────────────────────── -->
    <!--
        No onclick attributes — JS binds these via data-href.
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
        data-search-toggle buttons bound via JS.
        #uscitaButton triggers the date wrapper.
    -->
    <div class="search-bar">
        <input type="search" id="nameSearchInput"  class="js-hidden" placeholder="RICERCA NOME…">
        <input type="search" id="targaSearchInput" class="js-hidden" placeholder="RICERCA TARGA…">

        <div id="singleDateWrapper" class="js-hidden date-search-row">
            <input type="date" id="uscitaDateSearchInput">
            <button type="button" id="cercaSingolo">Cerca</button>
        </div>
    </div>

    <!-- ── Rientrare modal ──────────────────────────────────── -->
    <!--
        No form here. Clicking Registrati or Stanziali triggers a
        location.href redirect in JS to fai_rientrare_form.php with
        ?registration_code=...&destination=... as GET params.
        The CSRF check happens inside fai_rientrare_form.php on the
        final confirm POST.
        "Fai rientrare" buttons in rows carry only data-registration-code
        and data-name; JS stores the code in pendingRientrareCode.
    -->
    <div id="rientrareModal" class="modal js-hidden" role="dialog" aria-modal="true" aria-labelledby="rientrareTitle">
        <div class="modal-content rientrare-content">
            <h2 id="rientrareTitle">Dove far rientrare?</h2>
            <p id="rientrareClientName" class="rientrare-name"></p>
            <div class="rientrare-buttons">
                <button type="button" id="rientrareRegistrati">Registrati</button>
                <button type="button" id="rientrareStanziali">Stanziali</button>
            </div>
            <button type="button" id="rientrareCancel">Annulla</button>
        </div>
    </div>

    <!-- ── Notes modal ─────────────────────────────────────── -->
    <div id="notesModal" class="modal js-hidden" role="dialog" aria-modal="true">
        <div class="modal-content">
            <span class="close" aria-label="Chiudi">&times;</span>
            <p id="notesContent"></p>
        </div>
    </div>

    <!-- ── Usciti table ────────────────────────────────────── -->
    <!--
        Column index map (0-based) — must stay in sync with usciti_interfaccia.js:
          0  #
          1  Categoria
          2  Nazionalità
          3  Nominativo       ← nameSearch
          4  Targa            ← targaSearch
          5  Arrivo
          6  Uscita           ← dateSearch (Entry Timestamp)
          7  Piazzola
          8  Chiavetta
          9  Corrente
         10  Note / Auto
         11  Metodo di pagamento
         12  Pagato in area
         13  Pagato Stripe
         14  Totale
         15  Azioni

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
                <th>Arrivo</th>
                <th><button class="header-button" id="uscitaButton">Uscita</button></th>
                <th>Piazzola</th>
                <th>Chiavetta</th>
                <th>Corrente</th>
                <th>Note</th>
                <th>Metodo di pagamento</th>
                <th>Pagato in area</th>
                <th>Pagato Stripe</th>
                <th>Totale</th>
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

<script src="../js/usciti_interfaccia.js?v=4.1" defer></script>
</body>
</html>