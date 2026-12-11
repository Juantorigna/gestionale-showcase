<?php
declare(strict_types=1);

// ============================================================
//  db.php — Database connection include
//  Location : app/includes/db.php
//  Version  : 4.2
//
//  REQUIRES: bootstrap.php must be loaded first.
//            Uses GESTIONALE_ROOT constant defined there.
//
//  Provides:
//    • $pdo — PDO connection to the gestionale database (utf8mb4)
//
//  Reads credentials from GESTIONALE_ROOT/db.env.
//  Exits with HTTP 500 if db.env is missing, incomplete,
//  or the connection fails.
//
//  Usage (always after bootstrap.php):
//    require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';
//    require dirname(__DIR__, 2) . '/app/includes/db.php';
// ============================================================

// ── Guard: GESTIONALE_ROOT must exist ─────────────────────
if (!defined('GESTIONALE_ROOT')) {
    http_response_code(500);
    error_log('[db.php] GESTIONALE_ROOT is not defined — bootstrap.php was not loaded.');
    exit('Errore di configurazione. Contatta l\'amministratore.');
}

// ── Load db.env ───────────────────────────────────────────
$envPath = GESTIONALE_ROOT . DIRECTORY_SEPARATOR . 'db.env';

if (!is_file($envPath) || !is_readable($envPath)) {
    http_response_code(500);
    error_log('[db.php] db.env not found: ' . $envPath);
    exit('Errore di configurazione. Contatta l\'amministratore.');
}

$env = [];
foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v]       = explode('=', $line, 2);
    $env[trim($k)] = trim($v);
}

foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $required) {
    if (empty($env[$required])) {
        http_response_code(500);
        error_log("[db.php] Missing '{$required}' in db.env");
        exit('Errore di configurazione. Contatta l\'amministratore.');
    }
}

// ── PDO connection ────────────────────────────────────────
try {
    $pdo = new PDO(
        "mysql:host={$env['DB_HOST']};dbname={$env['DB_NAME']};charset=utf8mb4",
        $env['DB_USER'],
        $env['DB_PASS'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    error_log('[db.php] DB connection failed: ' . $e->getMessage());
    exit('Errore di connessione al database. Contatta l\'amministratore.');
}