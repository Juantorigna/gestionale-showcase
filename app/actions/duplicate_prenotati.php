<?php
// ============================================================
//  duplicate_prenotati.php — Duplicate action for `prenotazioni`
//  Location : app/actions/duplicate_prenotati.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: prenotati_interfaccia.php action dispatcher
//
//  Parent scope guarantees:
//    • Session started, validated, rotated
//    • CSRF already checked by dispatcher
//    • $pdo connected (PDO, ERRMODE_EXCEPTION, no emulated prepares)
//
//  This file: validates input → fetches source row →
//             generates unique code → INSERT duplicate → redirect → exit().
// ============================================================

// ── Input validation ──────────────────────────────────────
$registrationCode = trim((string)($_POST['registration_code'] ?? ''));
$registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

if ($registrationCode === '' || strlen($registrationCode) > 50) {
    error_log('[duplicate_prenotati] Invalid or missing registration_code.');
    header('Location: prenotati_interfaccia.php?error=invalid_code');
    exit();
}

// Produces 3 random uppercase letters + 5 random digits (e.g. "TKR48201").
// Retries up to 10 times; the UNIQUE INDEX is a hard DB-level guard
// against any theoretical race condition.
function generateUniqueCode(PDO $pdo): string
{
    $maxAttempts = 10;
    $letters     = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    for ($i = 0; $i < $maxAttempts; $i++) {
        $code =
            $letters[random_int(0, 25)] .
            $letters[random_int(0, 25)] .
            $letters[random_int(0, 25)] .
            str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        $stmt = $pdo->prepare(
            "SELECT 1 FROM `prenotazioni`
             WHERE `Registration Code` = :code
             LIMIT 1"
        );
        $stmt->execute([':code' => $code]);
        if (!$stmt->fetch()) {
            return $code;
        }
    }
    throw new RuntimeException(
        'Impossibile generare un codice univoco dopo ' . $maxAttempts . ' tentativi.'
    );
}

// ── Duplicate the row ─────────────────────────────────────
try {
    // Fetch the source row — only active bookings can be duplicated
    $stmtFetch = $pdo->prepare(
        "SELECT *
         FROM   `prenotazioni`
         WHERE  `Registration Code` = :code
           AND  `Active`            = 'Y'
         LIMIT  1"
    );
    $stmtFetch->execute([':code' => $registrationCode]);
    $row = $stmtFetch->fetch();

    if (!$row) {
        error_log(
            "[duplicate_prenotati] Row not found or inactive for code={$registrationCode}"
        );
        header('Location: prenotati_interfaccia.php?error=not_found');
        exit();
    }

    $newCode = generateUniqueCode($pdo);

    // INSERT — columns mirror the prenotazioni schema exactly.
    // Intentionally excluded:
    //   id_prenotazione  → AUTO_INCREMENT, DB assigns it
    //   Timestamp        → replaced with CURDATE()
    //   Mail Sent        → copied from source
    //   Today Mail       → copied from source
    $stmtInsert = $pdo->prepare(
        "INSERT INTO `prenotazioni` (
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
            :has_car,
            :arrival_dt,
            :departure_dt,
            :total_charge,
            CURDATE(),
            :data_consent,
            :mail_sent,
            :today_mail,
            :active
        )"
    );

    $stmtInsert->execute([
        ':registration_code'    => $newCode,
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
        ':has_car'              => $row['Has Car'],
        ':arrival_dt'           => $row['Arrival DateTime'],
        ':departure_dt'         => $row['Departure DateTime'],
        ':total_charge'         => $row['Total Charge'],
        ':data_consent'         => $row['Data Consent'],
        ':mail_sent'            => $row['Mail Sent'],
        ':today_mail'           => $row['Today Mail'],
        ':active'               => $row['Active'],
    ]);

} catch (RuntimeException $e) {
    error_log('[duplicate_prenotati] Code generation failed: ' . $e->getMessage());
    header('Location: prenotati_interfaccia.php?error=duplicate_failed');
    exit();
} catch (PDOException $e) {
    error_log('[duplicate_prenotati] INSERT failed: ' . $e->getMessage());
    header('Location: prenotati_interfaccia.php?error=duplicate_failed');
    exit();
}

// ── Success ───────────────────────────────────────────────
header('Location: prenotati_interfaccia.php');
exit();