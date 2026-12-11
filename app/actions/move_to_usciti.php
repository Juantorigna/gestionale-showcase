<?php
// ============================================================
//  move_to_usciti.php — Checkout action (registrati → usciti)
//  Location : app/actions/move_to_usciti.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: interfaccia.php action dispatcher
//
//  Parent scope guarantees:
//    • Session started, validated, rotated
//    • CSRF already checked by dispatcher
//    • $pdo connected (PDO, ERRMODE_EXCEPTION, no emulated prepares)
//
//  This file returns JSON.  The dispatcher sets Content-Type
//  and CSP headers for JSON before requiring this file.
//
//  Flow: validate inputs → SELECT FOR UPDATE → INSERT usciti
//        → DELETE registrati → COMMIT → JSON {success, message}
//
//  v4.1 — id_registrato removed from INSERT; AUTO_INCREMENT
//          assigns it in usciti, preventing PK collisions with
//          rows originating from stanziali or rimessaggi checkouts.
//          Matches the pattern in move_to_usciti_stanziali.php
//          and move_to_usciti_rimessaggi.php.
// ============================================================

// ── JSON error helper ─────────────────────────────────────
function jsonError(string $message, int $httpCode = 400): never
{
    http_response_code($httpCode);
    echo json_encode(
        ['success' => false, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    exit();
}

// ============================================================
//  1.  Input validation & sanitisation
// ============================================================

// ── Registration code ─────────────────────────────────────
$registrationCode = trim((string)($_POST['registration_code'] ?? ''));
$registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

if ($registrationCode === '') {
    jsonError('Codice di registrazione mancante.');
}
if (strlen($registrationCode) > 50) {
    jsonError('Codice di registrazione non valido.');
}

// ── Computed total due ────────────────────────────────────
$rawTotal = $_POST['computed_total_due'] ?? null;

if ($rawTotal === null || !is_numeric($rawTotal)) {
    jsonError('Importo non valido.');
}
$totalDue = round((float)$rawTotal, 2);

// After:
if ($totalDue < 0) {
    $totalDue = 0.00;
}

// ── Payment method — whitelist only ───────────────────────
$allowedMethods = ['CARTA', 'CONTANTI'];
$paymentMethods = [];

if ($totalDue > 0) {
    $raw = $_POST['payment_method'] ?? [];

    if (!is_array($raw)) {
        jsonError('Metodo di pagamento non valido.');
    }

    foreach ($raw as $m) {
        if (!in_array($m, $allowedMethods, true)) {
            jsonError('Metodo di pagamento non riconosciuto.');
        }
        $paymentMethods[] = $m;
    }

    if (empty($paymentMethods)) {
        jsonError('Selezionare un metodo di pagamento.');
    }
}

$paymentMethodStr = implode(', ', $paymentMethods);

// ============================================================
//  2.  Move row: registrati → usciti  (atomic transaction)
// ============================================================
try {
    $pdo->beginTransaction();

    // ── Lock and fetch the active row ─────────────────────
    $stmtFetch = $pdo->prepare(
        "SELECT *
         FROM   `registrati`
         WHERE  `Registration Code` = :code
           AND  `Active`            = 'Y'
         LIMIT  1
         FOR UPDATE"
    );
    $stmtFetch->execute([':code' => $registrationCode]);
    $row = $stmtFetch->fetch();

    if (!$row) {
        $pdo->rollBack();
        jsonError('Registrazione non trovata o ospite già uscito.', 404);
    }

    $idRegistrato = (int)$row['id_registrato'];

    // ── INSERT into usciti ────────────────────────────────
    // Note: id_registrato is AUTO_INCREMENT in usciti — we let
    // the DB assign it to prevent PK collisions with rows
    // originating from stanziali or rimessaggi checkouts.
    $stmtInsert = $pdo->prepare(
        "INSERT INTO `usciti` (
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
            `Active`,
            `Entry Timestamp`,
            `Payment Method`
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
            NOW(),
            :total_charge,
            :timestamp,
            :data_consent,
            :mail_sent,
            :today_mail,
            :active,
            NOW(),
            :payment_method
        )"
    );

    $stmtInsert->execute([
        ':registration_code'    => $row['Registration Code'],
        ':name'                 => $row['Name'],
        ':nationality'          => $row['Nationality'],
        ':telefono'             => $row['Telefono'],
        ':mail'                 => $row['Mail'],
        ':quanti'               => $row['Quanti'],
        ':category'             => $row['Category'],
        ':caravan_confirmation' => $row['Caravan Confirmation'],
        ':lunghezza'            => $row['Lunghezza'],
        ':plate'                => $row['Plate'],
        ':piazzola'             => $row['Piazzola'],
        ':chiavetta'            => $row['Chiavetta'],
        ':corrente'             => $row['Corrente'],
        ':notes'                => $row['Notes'],
        ':paid'                 => $row['Paid'],
        ':amount'               => $row['Amount'],
        ':paid_in_advance'      => $row['PaidInAdvance'],
        ':amount_advance'       => $row['AmountAdvance'],
        ':has_car'              => $row['Has Car'],
        ':arrival_dt'           => $row['Arrival DateTime'],
        ':total_charge'         => $totalDue,
        ':timestamp'            => $row['Timestamp'],
        ':data_consent'         => $row['Data Consent'],
        ':mail_sent'            => $row['Mail Sent'],
        ':today_mail'           => $row['Today Mail'],
        ':active'               => $row['Active'],
        ':payment_method'       => $paymentMethodStr,
    ]);

    // ── DELETE from registrati ────────────────────────────
    $stmtDelete = $pdo->prepare(
        "DELETE FROM `registrati`
         WHERE `id_registrato`     = :id
           AND `Registration Code` = :code"
    );
    $stmtDelete->execute([
        ':id'   => $idRegistrato,
        ':code' => $registrationCode,
    ]);

    if ($stmtDelete->rowCount() !== 1) {
        $pdo->rollBack();
        error_log(
            "[move_to_usciti] DELETE matched {$stmtDelete->rowCount()} rows " .
            "for id={$idRegistrato}, code={$registrationCode}"
        );
        jsonError('Eliminazione dal registro fallita.', 500);
    }

    $pdo->commit();

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[move_to_usciti] TX error: ' . $e->getMessage());
    jsonError('Errore del database durante il checkout.', 500);
}

// ============================================================
//  3.  Success
// ============================================================
http_response_code(200);
echo json_encode(
    ['success' => true, 'message' => 'Ospite registrato come uscito.'],
    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
exit();