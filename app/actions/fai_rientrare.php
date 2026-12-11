<?php
declare(strict_types=1);
require dirname(__DIR__, 1) . '/includes/bootstrap.php';
require dirname(__DIR__, 1) . '/includes/db.php';

// ============================================================
//  fai_rientrare.php — Re-entry action (usciti → registrati | stanziali)
//  Location : app/actions/fai_rientrare.php
//  Version  : 4.2
//
//  Group C action — uses bootstrap.php + db.php
//  Called by: direct POST (form action)
//
//  Parent includes provide:
//    • Security headers, CSP
//    • Session hardening, validation, rotation
//    • $_SESSION['csrf_token']
//    • $pdo (PDO, ERRMODE_EXCEPTION, no emulated prepares)
//    • GESTIONALE_ROOT constant
//    • h() helper
//
//  Atomically moves a row from `usciti` back into either
//  `registrati` or `stanziali`:
//    1. Validates CSRF + POST inputs.
//    2. Locks the row in `usciti` with SELECT … FOR UPDATE.
//    3. INSERTs the guest into the destination table,
//       resetting billing/stay fields for the new arrival:
//         - Arrival DateTime  = NOW()   (fresh arrival)
//         - Departure DateTime = NULL   (not yet checked out)
//         - Total Charge       = NULL   (no charge yet)
//         - Active             = 'Y'
//    4. DELETEs the row from `usciti`.
//    5. COMMITs and redirects to the destination dashboard.
//
//  On success  → 302 redirect to destination dashboard.
//  On error    → 302 redirect to usciti_interfaccia.php?error=…
// ============================================================

// ── 1. Method guard ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: usciti_interfaccia.php');
    exit();
}

// ── 2. CSRF — timing-safe comparison ────────────────────────
if (
    empty($_POST['csrf_token'])    ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])
) {
    error_log('[fai_rientrare.php] CSRF token mismatch.');
    header('Location: usciti_interfaccia.php?error=csrf');
    exit();
}

// ── 3. Input validation ─────────────────────────────────────

// ── 3a. Registration code ────────────────────────────────────
$registrationCode = trim((string)($_POST['registration_code'] ?? ''));
$registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

if ($registrationCode === '' || strlen($registrationCode) > 50) {
    error_log('[fai_rientrare.php] Invalid or missing registration_code.');
    header('Location: usciti_interfaccia.php?error=invalid_code');
    exit();
}

// ── 3b. Destination — strict whitelist ───────────────────────
//
//  Destination map:
//    key        → table name
//    redirect   → dashboard to redirect to on success
//
//  NOTE: stanziali has no `Chiavetta` column — the INSERT
//  for that destination deliberately omits it.
// ──────────────────────────────────────────────────────────────
const DESTINATION_MAP = [
    'registrati' => [
        'table'    => 'registrati',
        'redirect' => 'interfaccia.php',
    ],
    'stanziali' => [
        'table'    => 'stanziali',
        'redirect' => 'stanziali_interfaccia.php',
    ],
];

$destination = trim((string)($_POST['destination'] ?? ''));

if (!array_key_exists($destination, DESTINATION_MAP)) {
    error_log('[fai_rientrare.php] Invalid destination: ' . $destination);
    header('Location: usciti_interfaccia.php?error=invalid_destination');
    exit();
}

$targetTable  = DESTINATION_MAP[$destination]['table'];
$redirectOnOk = DESTINATION_MAP[$destination]['redirect'];

// ============================================================
//  4.  Move row: usciti → registrati | stanziali  (atomic)
//
//  Field reset policy on re-entry (fresh stay):
//    • Arrival DateTime  → NOW()
//    • Departure DateTime→ NULL
//    • Total Charge      → NULL
//    • Active            → 'Y'
//
//  Fields carried over unchanged from usciti:
//    • All personal / vehicle data (Name, Plate, Category …)
//    • Paid / Amount / PaidInAdvance / AmountAdvance
//      (historical payment record is preserved)
//    • Notes, Corrente, Piazzola, etc.
//
//  Fields NOT present in registrati / stanziali and
//  therefore silently dropped:
//    • Entry Timestamp  (usciti-only)
//    • Payment Method   (usciti-only)
//    • Chiavetta        (stanziali has no such column)
// ============================================================
try {
    $pdo->beginTransaction();

    // ── 4a. Lock and fetch the row from usciti ──────────────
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
        error_log("[fai_rientrare.php] Record not found in usciti: {$registrationCode}");
        header('Location: usciti_interfaccia.php?error=not_found');
        exit();
    }

    $idUsciti = (int)$row['id_registrato'];

    // ── 4b. INSERT into destination table ───────────────────
    //
    //  Two separate INSERT statements because stanziali
    //  has no Chiavetta column. Using a single statement
    //  with conditional column lists would require dynamic
    //  SQL, which is harder to audit.
    // ────────────────────────────────────────────────────────

    if ($destination === 'registrati') {

        // registrati has Chiavetta (VARCHAR 3); cast from INT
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
                NOW(),
                NULL,
                NULL,
                CURDATE(),
                :data_consent,
                :mail_sent,
                :today_mail,
                'Y'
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
            ':chiavetta'            => (string)($row['Chiavetta'] ?? ''),
            ':corrente'             => $row['Corrente'],
            ':notes'                => $row['Notes'],
            ':paid'                 => $row['Paid'],
            ':amount'               => $row['Amount'],
            ':paid_in_advance'      => $row['PaidInAdvance'],
            ':amount_advance'       => $row['AmountAdvance'],
            ':has_car'              => $row['Has Car'],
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
                NOW(),
                NULL,
                NULL,
                CURDATE(),
                :data_consent,
                :mail_sent,
                :today_mail,
                'Y'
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
            ':corrente'             => $row['Corrente'],
            ':notes'                => $row['Notes'],
            ':paid'                 => $row['Paid'],
            ':amount'               => $row['Amount'],
            ':paid_in_advance'      => $row['PaidInAdvance'],
            ':amount_advance'       => $row['AmountAdvance'],
            ':has_car'              => $row['Has Car'],
            ':data_consent'         => $row['Data Consent'],
            ':mail_sent'            => $row['Mail Sent'],
            ':today_mail'           => $row['Today Mail'],
        ]);
    }

    // ── 4c. DELETE from usciti ──────────────────────────────
    //
    //  Both id_registrato AND Registration Code are used in
    //  the WHERE clause — same defensive pattern as
    //  move_to_usciti.php — to prevent accidentally deleting
    //  the wrong row if ids were ever recycled.
    // ────────────────────────────────────────────────────────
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
            "[fai_rientrare.php] DELETE matched {$stmtDelete->rowCount()} rows " .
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
    error_log('[fai_rientrare.php] TX error: ' . $e->getMessage());
    header('Location: usciti_interfaccia.php?error=db_error');
    exit();
}

// ============================================================
//  5.  Success — redirect to destination dashboard
// ============================================================
header('Location: ' . $redirectOnOk);
exit();