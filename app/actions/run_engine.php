<?php
// ============================================================
//  run_engine.php — "Alloca piazzole": run the engine ONE extra time, now
//  Location : app/actions/run_engine.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: mappa.php action dispatcher (form_action = 'engine_run')
//
//  Parent scope guarantees: session valid, CSRF checked, JSON content type sent, $pdo connected.
//  Returns JSON {success, message?, dryRun?}.
//
//  What it is: the same run the Apps Script timer starts every 15 minutes (allocate the pitches, check
//  availability, write the blocks into config2.json), started by the manager on demand. It does NOT replace
//  or change the timer. It calls the same function as main/api/auto_assign.php (automationExecuteRun in
//  automation.php), so it follows the same settings of automation.env and leaves the same audit row in
//  auto_assign_log:
//    • AUTOASSIGN_ENABLED=0   the kill switch also stops this button;
//    • AUTOASSIGN_DRY_RUN     "0" = the run saves; anything else = a trial run, nothing saved (reported as such);
//    • AUTOASSIGN_WRITE_CONFIG  "0" = pitches saved, config2.json left alone.
//  Two runs never overlap: the engine's own lock makes the second one step aside ("busy").
//
//  No signature or nonce is needed here (those protect the PUBLIC endpoint): the caller is a logged-in
//  user whose CSRF token has been checked by the dispatcher.
// ============================================================

require_once dirname(__DIR__) . '/includes/automation.php';

/** Answer with an error and stop. The detail for the manager goes to the server log, never into the answer. */
function engineRunFail(string $message, int $httpCode = 500): never
{
    http_response_code($httpCode);
    echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit();
}

// The session is no longer needed (login and CSRF are checked). Release its lock now, or the manager's other
// requests (another tab, the map refresh) would wait until this run is over.
session_write_close();

// A run takes a few seconds. If the browser gives up halfway, finish anyway: the pitch transaction is atomic,
// and stopping between "pitches saved" and "config2.json saved" would leave the public form out of date.
ignore_user_abort(true);
set_time_limit(120);

try {
    $settings = automationLoadSettings(GESTIONALE_ROOT . DIRECTORY_SEPARATOR . 'automation.env');
} catch (AutomationException $e) {
    error_log('[run_engine] settings: ' . $e->getMessage());
    engineRunFail('Impostazioni dei motori non disponibili (automation.env).');
}
if (!$settings['enabled']) {
    engineRunFail('Motori disattivati (AUTOASSIGN_ENABLED=0 in automation.env).', 503);
}

try {
    automationEnsureTables($pdo);
    $result = automationExecuteRun($pdo, new DateTimeImmutable('now'), $settings);
} catch (Throwable $e) {
    // PitchFreezeException (broken pitch_freezes.json, fail closed), database errors, anything unforeseen.
    // automationExecuteRun() has already closed the audit row as 'error'.
    error_log('[run_engine] run failed: ' . get_class($e) . ': ' . $e->getMessage());
    engineRunFail('Il giro non è riuscito. Il dettaglio è nel registro del server.');
}

// The failure reasons below are the engine's own sentences (the same ones stored in auto_assign_log.summary).
// Unlike the public endpoint, this answer goes to a logged-in manager, so the reason is shown: "something failed"
// alone gives nothing to act on. It is also written to the server log.
$reason = static function (string $text): string {
    return mb_substr(trim($text), 0, 200);
};
switch ($result['status']) {
    case 'busy':
        engineRunFail('Un altro giro è già in corso. Riprovare tra poco.', 409);
    case 'integrity':
        $problem = $reason((string) ($result['summary']['problems'][0] ?? ''));
        error_log('[run_engine] integrity: ' . $problem);
        engineRunFail('Controlli di coerenza non superati: nulla è stato salvato.' . ($problem !== '' ? " ({$problem})" : ''));
    case 'availability_error':
        $detail = $reason((string) ($result['summary']['availabilityError'] ?? ''));
        error_log('[run_engine] availability: ' . $detail);
        engineRunFail('Piazzole salvate, ma i blocchi in config2.json non sono stati aggiornati' . ($detail !== '' ? ": {$detail}" : '.'));
}

echo json_encode(['success' => true, 'dryRun' => $result['dryRun']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
exit();
