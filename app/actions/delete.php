<?php
// ============================================================
//  delete.php — Soft-delete action for `registrati`
//  Location : app/actions/delete.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: interfaccia.php action dispatcher
//
//  Parent scope guarantees:
//    • Session started, validated, rotated
//    • CSRF already checked by dispatcher (hash_equals)
//    • $pdo connected (PDO, ERRMODE_EXCEPTION, no emulated prepares)
//
//  This file: validates input → soft-deletes → redirects → exit().
// ============================================================

// ── Input validation ──────────────────────────────────────
$registrationCode = trim((string)($_POST['registration_code'] ?? ''));
$registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

if ($registrationCode === '' || strlen($registrationCode) > 50) {
    error_log('[delete] Invalid or missing registration_code.');
    header('Location: interfaccia.php?error=invalid_code');
    exit();
}

// ── Soft delete + anonymise: Active Y → N ─────────────────
// GDPR Art. 5(1)(e): once staff delete a row nobody needs the guest's
// identity any more, so personal columns are wiped in the SAME statement.
// Kept: Registration Code, dates, amounts, Data Consent (fiscal / consent proof).
try {
    $stmt = $pdo->prepare(
        "UPDATE `registrati`
            SET `Active`      = 'N',
                `Name`        = 'ANONYMIZED',
                `Mail`        = 'anonymized@deleted.invalid',
                `Telefono`    = NULL,
                `Plate`       = 'ANONYMIZED',
                `Nationality` = NULL,
                `Notes`       = NULL
          WHERE `Registration Code` = :code
            AND `Active`            = 'Y'
          LIMIT 1"
    );
    $stmt->execute([':code' => $registrationCode]);

    if ($stmt->rowCount() !== 1) {
        error_log(
            "[delete] UPDATE matched {$stmt->rowCount()} rows " .
            "for code={$registrationCode}"
        );
        header('Location: interfaccia.php?error=not_found');
        exit();
    }
} catch (PDOException $e) {
    error_log('[delete] UPDATE failed: ' . $e->getMessage());
    header('Location: interfaccia.php?error=delete_failed');
    exit();
}

// ── Success ───────────────────────────────────────────────
header('Location: interfaccia.php');
exit();