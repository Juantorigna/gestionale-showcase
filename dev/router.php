<?php
declare(strict_types=1);

// ============================================================
//  router.php — Dev-only request router for `php -S` (see dev/run.sh)
//  Location : dev/router.php
//
//  PHP's built-in web server runs this file first for EVERY request.
//  Returning false means "serve the requested file normally".
//
//  Why it exists: the public reservations app serves the availability config to
//  the booking form as /reservations/main/config2.php. That script is not in this
//  repository and does not exist on a dev machine. This router stands in for it:
//  it returns the same MERGED view (hand-made blocks plus the engine's "auto"
//  blocks, see configMerged() in app/includes/config_store.php), so a developer
//  can open the URL and see exactly what the public form would receive.
//  bUI.php does not use it: it reads its own data from bUI.php?data=1.
//  Production never runs this file; it lives outside main/.
// ============================================================

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/reservations/main/config2.php') {
    $file = getenv('GESTIONALE_CONFIG_JSON') ?: '';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    require_once dirname(__DIR__) . '/app/includes/config_store.php';
    try {
        echo json_encode(configMerged(configRead($file)), JSON_UNESCAPED_SLASHES);
    } catch (ConfigStoreException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to parse configuration data.']);
    }
    return true;   // request fully handled here
}

return false;      // everything else: serve normally from main/
