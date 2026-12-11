<?php
// ============================================================
//  unfreeze_pitch.php — Remove a "frozen pitch" entry
//  Location : app/actions/unfreeze_pitch.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: mappa.php action dispatcher (form_action = 'freeze_remove')
//
//  Parent scope guarantees: session valid, CSRF checked, JSON content type sent.
//  Returns JSON {success, message?, freezes?}.
//
//  Removal is by `id`, never by pitch number: two freezes may exist on the same
//  pitch (different periods) and only the chosen one must go.
//
//  Two ways to call it (same action, same JSON answer):
//    id=abc123...        remove ONE entry          (the "Riattiva" button of a row)
//    ids[]=abc&ids[]=def remove SEVERAL entries    (the "Riattiva selezionate" button)
//  Several ids are removed inside ONE pitchFreezeMutate() call: the file is locked,
//  read, filtered and written once. Either all the found entries go or, if the
//  write fails, none does. Looping over the single call from the browser would
//  rewrite the file N times and could stop halfway.
// ============================================================

require_once dirname(__DIR__) . '/includes/pitch_freeze.php';

if (!function_exists('jsonError')) {
    function jsonError(string $message, int $httpCode = 400): never
    {
        http_response_code($httpCode);
        echo json_encode(
            ['success' => false, 'message' => $message],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        exit();
    }
}

// ── 1. Collect the ids to remove ─────────────────────────────
// $_POST['ids'] is an array only when the browser sent ids[]=...; a plain string there is tampering.
$rawIds = [];
if (isset($_POST['ids'])) {
    if (!is_array($_POST['ids'])) {
        jsonError('Identificativo non valido.');
    }
    $rawIds = $_POST['ids'];
} elseif (isset($_POST['id'])) {
    $rawIds = [$_POST['id']];   // single removal: treated as a list of one
}

// Every id must look like the ones pitch_freeze.php generates (12 hex characters).
// array_unique drops a repeated id so the count below stays honest.
$ids = [];
foreach ($rawIds as $raw) {
    $id = trim((string)(is_scalar($raw) ? $raw : ''));
    if (preg_match('/^[a-f0-9]{12}$/', $id) !== 1) {
        jsonError('Identificativo non valido.');
    }
    $ids[] = $id;
}
$ids = array_values(array_unique($ids));

if ($ids === []) {
    jsonError('Nessuna esclusione selezionata.');
}
if (count($ids) > 200) {   // far above any real list; a guard against an absurd request
    jsonError('Troppe esclusioni in una sola richiesta.');
}

// ── 2. Remove them in one locked read-modify-write ────────────
$removed = 0;
try {
    $saved = pitchFreezeMutate(
        pitchFreezePath(),
        function (array $all) use ($ids, &$removed): array {
            // in_array(..., true) is a strict comparison: '0e12' must not match '0e99'.
            $kept    = array_values(array_filter($all, fn (array $e): bool => !in_array($e['id'], $ids, true)));
            $removed = count($all) - count($kept);
            return $kept;
        }
    );
} catch (PitchFreezeException $e) {
    error_log('[unfreeze_pitch] ' . $e->getMessage());
    jsonError('Impossibile modificare le esclusioni. Controllare il file delle esclusioni.', 500);
}

if ($removed === 0) {
    // Already removed (for instance from another browser tab): report it, but return the current list.
    jsonError('Esclusione non trovata: forse è già stata rimossa. Ricaricare la pagina.', 404);
}

// If only SOME ids were missing (removed from another tab meanwhile) the goal is still reached:
// those entries are gone. `removed` tells the browser how many this call actually deleted.
echo json_encode(
    [
        'success'  => true,
        'removed'  => $removed,
        'freezes'  => pitchFreezeForBrowser($saved, date('Y-m-d H:i:s')),
    ],
    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
exit();
