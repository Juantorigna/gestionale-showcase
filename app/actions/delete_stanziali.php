<?php
// ============================================================
//  delete_stanziali.php — Soft-delete a row in `stanziali`
//  Location : app/actions/delete_stanziali.php
//  Version  : 4.0
//
//  *** PURE INCLUDE — NOT WEB-ACCESSIBLE ***
//  Required by: stanziali_interfaccia.php action dispatcher
//
//  Parent scope guarantees:
//    • Session started, validated, rotated (bootstrap.php)
//    • Security headers set (bootstrap.php)
//    • CSRF token generated (bootstrap.php)
//    • $pdo connected (db.php — ERRMODE_EXCEPTION, no emulated prepares)
//    • Request method is POST (dispatcher guard)
//
//  This file: CSRF check → input validation → soft-delete → redirect → exit()
//
//  Security checklist:
//    ✔ CSRF via hash_equals() (timing-safe)
//    ✔ Input sanitised: trim, control-char strip, length cap
//    ✔ PDO prepared statement
//    ✔ Soft delete — no physical row removal
//    ✔ rowCount() guard — exactly 1 row expected
//    ✔ error_log() on every failure path
//    ✔ Redirect-and-exit on every branch
// ============================================================

// ── CSRF — timing-safe comparison ────────────────────────
if (
    empty($_POST['csrf_token'])    ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])
) {
    error_log('[delete_stanziali] CSRF token mismatch.');
    header('Location: stanziali_interfaccia.php?error=csrf');
    exit();
}

// ── Input validation ──────────────────────────────────────
$registrationCode = trim((string)($_POST['registration_code'] ?? ''));
$registrationCode = str_replace(["\r", "\n", "\t"], '', $registrationCode);

if ($registrationCode === '' || strlen($registrationCode) > 50) {
    error_log('[delete_stanziali] Invalid or missing registration_code.');
    header('Location: stanziali_interfaccia.php?error=invalid_code');
    exit();
}

// ── Soft delete + anonymise: Active Y → N ─────────────────
// GDPR Art. 5(1)(e): once staff delete a row nobody needs the guest's
// identity any more, so personal columns are wiped in the SAME statement.
// Kept: Registration Code, dates, amounts, Data Consent (fiscal / consent proof).
try {
    $stmt = $pdo->prepare(
        "UPDATE `stanziali`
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
            "[delete_stanziali] UPDATE matched {$stmt->rowCount()} rows " .
            "for code={$registrationCode}"
        );
        header('Location: stanziali_interfaccia.php?error=not_found');
        exit();
    }
} catch (PDOException $e) {
    error_log('[delete_stanziali] UPDATE failed: ' . $e->getMessage());
    header('Location: stanziali_interfaccia.php?error=delete_failed');
    exit();
}

// ── Success ───────────────────────────────────────────────
header('Location: stanziali_interfaccia.php');
exit();