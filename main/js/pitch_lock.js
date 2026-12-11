'use strict';

// ============================================================
//  pitch_lock.js — "Non spostare da questa piazzola" checkbox behaviour
//  Location : main/js/pitch_lock.js
//  Used by  : prenota.php, edit_prenotati.php
//
//  What it does
//    The lock tells the pitch engine "never move this reservation off its
//    pitch". With no pitch there is nothing to keep, so:
//      • no pitch selected  → the box is disabled and unticked;
//      • a pitch selected   → the box can be ticked.
//
//  Why it is only a convenience
//    The server applies the same rule (prenota.php / edit_prenotati.php force
//    'N' when Piazzola is empty). Anything in the browser can be bypassed, so
//    the server check is the real one; this file only keeps the screen honest.
//
//  Why a separate file
//    Both pages need the same behaviour. One file, loaded by both, means one
//    place to change it. The page CSP is default-src 'self', so inline
//    <script> is not allowed anyway.
// ============================================================

document.addEventListener('DOMContentLoaded', function () {
    var pitch = document.getElementById('piazzola');
    var lock  = document.getElementById('pitchLocked');
    if (!pitch || !lock) {
        return;   // page without the two fields: nothing to do
    }

    function sync() {
        var hasPitch = pitch.value !== '';
        lock.disabled = !hasPitch;
        if (!hasPitch) {
            lock.checked = false;   // clearing the pitch clears the lock
        }
    }

    pitch.addEventListener('change', sync);
    sync();   // initial state: on the edit page a pitch may already be set
});
