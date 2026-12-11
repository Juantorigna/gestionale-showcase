<?php
declare(strict_types=1);
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Rome');

// ============================================================
//  bootstrap.php — Shared security & session boilerplate
//  Location : app/includes/bootstrap.php
//  Version  : 4.3
//
//  Every authenticated page requires this file FIRST.
//  Provides:
//    • Security response headers (SAMEORIGIN variant)
//    • Session hardening + start
//    • Session validation (user_id + username)
//    • Inactivity timeout (1 hour)
//    • Session-ID rotation (every 30 minutes)
//    • CSRF token generation
//    • h() HTML-escape helper
//    • GESTIONALE_ROOT constant (domain root path)
//
//  Usage from main/php/:
//    require dirname(__DIR__, 2) . '/app/includes/bootstrap.php';
//
//  Usage from app/actions/:
//    require dirname(__DIR__, 1) . '/includes/bootstrap.php';
//
//  Does NOT open a database connection — require db.php
//  separately if the page needs MySQL.
//
//  NOT used by:
//    • login.php           (different headers, no session gate)
//    • move_to_usciti.php  (JSON API, different headers/error flow)
//    • fai_rientrare.php   (custom redirect helper, different headers)
// ============================================================

// ── Security headers — before any output ──────────────────
header("X-Frame-Options: SAMEORIGIN");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Permissions-Policy: geolocation=(), camera=(), microphone=()");
header(
    "Content-Security-Policy: " .
    "default-src 'self'; " .
    "style-src 'self'; " .
    "script-src 'self'; " .
    "img-src 'self' data:; " .
    "form-action 'self'; " .
    "frame-ancestors 'self';"
);
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

// ── Session hardening — must happen before session_start() ─
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure',   '1');
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies','1');

// ── Cheap early exit for anonymous requests ───────────────
// A visitor with no session cookie cannot be logged in. Without this check,
// session_start() below would create a brand-new session file on disk for
// every such request, only for the validation further down to destroy it
// again. Bailing out here costs nothing: no file is created, no file is read.
// session_name() is the cookie name PHP uses for the session ("PHPSESSID"
// by default; this project never changes it).
// This is a performance shortcut, not a security check: a forged cookie
// still passes this line and is rejected by the validation below.
if (empty($_COOKIE[session_name()])) {
    header('Location: login.php');
    exit();
}

session_start();

// ── Session validation ────────────────────────────────────
$session_valid =
    !empty($_SESSION['user_id'])  && is_string($_SESSION['user_id'])  &&
    !empty($_SESSION['username']) && is_string($_SESSION['username']);

if (!$session_valid) {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit();
}

// Inactivity timeout: 1 hour
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 3600)) {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit();
}
$_SESSION['last_activity'] = time();

// Rotate session ID every 30 minutes
if (!isset($_SESSION['created'])) {
    $_SESSION['created'] = time();
} elseif (time() - $_SESSION['created'] > 1800) {
    session_regenerate_id(true);
    $_SESSION['created'] = time();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── Helpers ───────────────────────────────────────────────

/**
 * HTML-escape a string for safe output in HTML attributes and content.
 */
function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// ── Root path constant ────────────────────────────────────
//
//  Filesystem layout (live):
//    example-site/          ← domain root  (GESTIONALE_ROOT)
//    ├── db.env
//    ├── gestionale.env
//    └── gestionale/
//        └── app-folder/
//            ├── app/
//            │   ├── actions/
//            │   └── includes/     ← this file lives here
//            └── main/
//                └── php/
//
//  Depth from app/includes/:
//    dirname 1 = app/
//    dirname 2 = app-folder/
//    dirname 3 = gestionale/
//    dirname 4 = example-site/   ← domain root
//
//  Same depth as main/php/ (both are 2 levels below app-folder/).
//
//
//  Dev override: if the environment variable GESTIONALE_ROOT is set (see
//  dev/run.sh), it replaces the computed path so a development copy reads its
//  db.env / gestionale.env from a local folder, never from production.
//  In production the variable is not set, so behaviour is unchanged.
//  getenv() returns false when the variable is absent; "?:" then falls
//  through to the original computation.
define('GESTIONALE_ROOT', getenv('GESTIONALE_ROOT') ?: dirname(__DIR__, 4));