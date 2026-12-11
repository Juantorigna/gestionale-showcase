<?php
// ============================================================
//  freeze_pitch.php — Add a "frozen pitch" (kept out of the auto assignment)
//  Location : app/actions/freeze_pitch.php
//
//  *** INTERNAL INCLUDE ONLY — NOT WEB-ACCESSIBLE ***
//  Required by: mappa.php action dispatcher (form_action = 'freeze_add')
//  One request can freeze several pitches (field pitches[]): one entry per
//  pitch, all with the same period and note, saved together or not at all.
//
//  Parent scope guarantees:
//    • Session started, validated, rotated
//    • CSRF already checked by the dispatcher
//    • Content-Type: application/json already sent
//
//  This file returns JSON {success, message?, freezes?}.
//  Flow: validate the form fields -> locked read-modify-write of
//  pitch_freezes.json -> JSON with the full list.
//
//  Why validation appears twice: here, to give the user a clear Italian
//  message; and again inside pitchFreezeMutate(), which refuses to save
//  anything invalid whatever the caller did. The second one is the safety net.
// ============================================================

require_once dirname(__DIR__) . '/includes/pitch_freeze.php';

// ── JSON error helper (same contract as the other actions) ─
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

// ── Input validation ──────────────────────────────────────
// pitches[] arrives as a PHP array. Anything else (a plain string, nothing) is refused.
$pitchesRaw = $_POST['pitches'] ?? null;
if (!is_array($pitchesRaw) || $pitchesRaw === []) {
    jsonError('Scegliere almeno una piazzola.');
}
if (count($pitchesRaw) > 49) {
    jsonError('Troppe piazzole selezionate.');
}
$pitches = [];
foreach ($pitchesRaw as $raw) {
    $raw = is_string($raw) ? trim($raw) : '';
    if (preg_match('/^\d{1,2}$/', $raw) !== 1 || (int)$raw < 1 || (int)$raw > 49) {
        jsonError('Piazzola non valida: indicare numeri da 1 a 49.');
    }
    $pitches[(int)$raw] = true;   // a key, so a repeated number collapses into one
}
$pitches = array_keys($pitches);
sort($pitches);

$from = trim((string)($_POST['from'] ?? ''));
if (!pitchFreezeIsDate($from)) {
    jsonError('Data di inizio non valida.');
}

// "forever" checked = no end date; otherwise an end date is required.
$forever = ($_POST['forever'] ?? '') === '1';
$to      = null;
if (!$forever) {
    $to = trim((string)($_POST['to'] ?? ''));
    if (!pitchFreezeIsDate($to)) {
        jsonError('Data di fine non valida (oppure scegliere "fino a riattivazione").');
    }
    if ($to <= $from) {
        jsonError('La data di fine deve essere successiva a quella di inizio.');
    }
}

// Weekly repeat (optional): chosen weekdays, whole day or between two times. The period above is then the
// time the repetition is valid. pitchFreezeMutate() validates it again.
$repeat = null;
if (($_POST['repeat'] ?? '') === '1') {
    $daysRaw = $_POST['weekdays'] ?? null;
    if (!is_array($daysRaw) || $daysRaw === []) {
        jsonError('Scegliere almeno un giorno della settimana.');
    }
    $days = [];
    foreach ($daysRaw as $day) {
        if (!is_string($day) || preg_match('/^[1-7]$/', $day) !== 1) {
            jsonError('Giorno della settimana non valido.');
        }
        $days[(int)$day] = true;
    }
    $days = array_keys($days);
    sort($days);

    if (($_POST['all_day'] ?? '') === '1') {
        $repeat = ['days' => $days, 'start' => null, 'end' => null];
    } else {
        $timeFrom = trim((string)($_POST['time_from'] ?? ''));
        $timeTo   = trim((string)($_POST['time_to'] ?? ''));
        $startMin = pitchFreezeTimeToMinutes($timeFrom);
        $endMin   = pitchFreezeTimeToMinutes($timeTo);
        if ($startMin === null || $endMin === null) {
            jsonError('Indicare l\'orario di inizio e di fine, oppure "Tutto il giorno".');
        }
        if ($endMin <= $startMin) {
            jsonError('L\'orario di fine deve essere successivo a quello di inizio.');
        }
        $repeat = ['days' => $days, 'start' => $timeFrom, 'end' => $timeTo];
    }
}

$note = trim((string)($_POST['note'] ?? ''));
if (mb_strlen($note) > PITCH_FREEZE_MAX_NOTE) {
    jsonError('Nota troppo lunga (massimo ' . PITCH_FREEZE_MAX_NOTE . ' caratteri).');
}

// ── Save ──────────────────────────────────────────────────
$created = date('Y-m-d H:i:s');
$alreadyPermanent = [];

try {
    $saved = pitchFreezeMutate(
        pitchFreezePath(),
        function (array $all) use ($pitches, $from, $to, $note, $created, $repeat, &$alreadyPermanent): array {
            // Checked here, inside the lock, so two people saving at once cannot both slip through.
            // A pitch already frozen for good (one plain "until removed" rule) gains nothing from a second plain
            // "until removed" rule, so that one is refused. Everything else LAYERS on a pitch: a dated freeze, a weekly
            // rule, another weekly rule (the picker shows it, it does not block it). Weekly entries are separate
            // things (another weekday or hours can be added next to a permanent freeze), so they are
            // neither counted here nor refused here.
            foreach ($all as $e) {
                if ($repeat === null && $e['to'] === null && !isset($e['repeat']) && in_array($e['pitch'], $pitches, true)) {
                    $alreadyPermanent[] = $e['pitch'];
                }
            }
            if ($alreadyPermanent !== []) {
                return $all;   // nothing changes; reported below
            }

            foreach ($pitches as $pitch) {
                $entry = [
                    'id'      => bin2hex(random_bytes(6)),   // 12 hex characters, unique enough for <= 200 entries
                    'pitch'   => $pitch,
                    'from'    => $from,
                    'to'      => $to,
                    'note'    => $note,
                    'created' => $created,
                ];
                if ($repeat !== null) {
                    $entry['repeat'] = $repeat;
                }
                $all[] = $entry;
            }
            return $all;   // pitchFreezeMutate validates the whole list, incl. the 200-entry cap
        }
    );
} catch (PitchFreezeException $e) {
    // Details go to the log only (a message with file paths helps attackers, not the manager).
    error_log('[freeze_pitch] ' . $e->getMessage());
    jsonError('Impossibile salvare le esclusioni (file illeggibile o troppe voci).', 500);
}

if ($alreadyPermanent !== []) {
    $list = implode(', ', array_unique($alreadyPermanent));
    jsonError("Già escluse fino a riattivazione: piazzola {$list}. Riattivarle prima di ridefinire il periodo.", 409);
}

echo json_encode(
    ['success' => true, 'freezes' => pitchFreezeForBrowser($saved, date('Y-m-d H:i:s'))],
    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
exit();
