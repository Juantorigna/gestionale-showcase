<?php
// ============================================================
//  delete_prenotati.php — Soft-delete action for `prenotazioni`
//  Location : app/actions/delete_prenotati.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: prenotati_interfaccia.php action dispatcher
//
//  Parent scope guarantees:
//    • Session started, validated, rotated
//    • CSRF already checked by dispatcher
//    • $pdo connected (PDO, ERRMODE_EXCEPTION, no emulated prepares)
//
//  This file: validates input → soft-deletes → redirects → exit().
// ============================================================

// ── Input validation ──────────────────────────────────────
$registrationCode = trim((string)($_POST['registration_code'] ?? ''));
$registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

if ($registrationCode === '' || strlen($registrationCode) > 50) {
    error_log('[delete_prenotati] Invalid or missing registration_code.');
    header('Location: prenotati_interfaccia.php?error=invalid_code');
    exit();
}

// ── Soft delete: Active Y → N ─────────────────────────────
try {
    $stmt = $pdo->prepare(
        "UPDATE `prenotazioni`
            SET `Active` = 'N'
          WHERE `Registration Code` = :code
            AND `Active`            = 'Y'
          LIMIT 1"
    );
    $stmt->execute([':code' => $registrationCode]);

    if ($stmt->rowCount() !== 1) {
        error_log(
            "[delete_prenotati] UPDATE matched {$stmt->rowCount()} rows " .
            "for code={$registrationCode}"
        );
        header('Location: prenotati_interfaccia.php?error=not_found');
        exit();
    }
} catch (PDOException $e) {
    error_log('[delete_prenotati] UPDATE failed: ' . $e->getMessage());
    header('Location: prenotati_interfaccia.php?error=delete_failed');
    exit();
}

// ── Success ───────────────────────────────────────────────
header('Location: prenotati_interfaccia.php');
exit();