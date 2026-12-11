<?php
declare(strict_types=1);

// ============================================================
//  own_pitches.php — Dev helper: pitches 45-49 closed the way the manager closes them
//  Location : dev/own_pitches.php   (DEV only, included by seed.php and scenario.php)
//
//  The manager uses pitches 45-49 for other things and wants the engine to leave them alone. The engine has
//  no hard-coded rule for that: they are kept out of the assignment by five ordinary PERMANENT freezes
//  ("Fino a riattivazione"), made in the map sidebar like any other freeze. In production the manager creates
//  them there (README, "Pitches 45-49"). This file does the same for the dev database, so dev behaves
//  like production: without these entries the engine WOULD fill 45-49.
//
//  Provides:
//    • DEV_OWN_PITCHES                   — the pitch numbers
//    • devEnsureOwnPitchFreezes($dir)    — add the missing permanent freezes to <dir>/pitch_freezes.json
// ============================================================

const DEV_OWN_PITCHES = [45, 46, 47, 48, 49];

/**
 * Make sure every pitch of DEV_OWN_PITCHES has a permanent freeze in $dir/pitch_freezes.json.
 * Other entries in the file are kept as they are; a pitch that already has a permanent entry is not doubled.
 * An unreadable file is replaced: this is dev data.
 *
 * @param string $dir The folder of the freeze file (<dev root>/gestionale_data).
 */
function devEnsureOwnPitchFreezes(string $dir): void
{
    is_dir($dir) || mkdir($dir, 0775, true);
    $file = $dir . '/pitch_freezes.json';

    $entries = [];
    if (is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        $entries = is_array($data) && is_array($data['frozen'] ?? null) ? $data['frozen'] : [];
    }

    foreach (DEV_OWN_PITCHES as $pitch) {
        foreach ($entries as $e) {
            // array_key_exists, not `??`: a JSON null ('until removed') must not look like a missing key
            if (($e['pitch'] ?? null) === $pitch && array_key_exists('to', $e) && $e['to'] === null && !isset($e['repeat'])) {
                continue 2;   // already frozen for good
            }
        }
        $entries[] = [
            'id'      => sprintf('0b%010x', $pitch),   // 12 hex characters, like the ids the sidebar creates
            'pitch'   => $pitch,
            'from'    => date('Y-m-d'),
            'to'      => null,
            'note'    => 'Uso proprio',
            'created' => date('Y-m-d H:i:s'),
        ];
    }

    file_put_contents($file, json_encode(['frozen' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
