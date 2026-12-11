'use strict';

// ============================================================
//  mappa_engine.js — "Alloca piazzole" button of the map page  v4.7
//
//  What it does
//    One click runs the automatic engine ONE extra time, right now: it allocates the pitches, checks
//    availability and updates the blocks the public booking form applies (config2.json). The engine keeps
//    running every 15 minutes through the Apps Script timer; this button only adds a run whenever the manager
//    wants one (after a manual change, for example).
//
//  What you see
//    • While the run goes on the button is disabled (a run takes a few seconds, and two cannot overlap).
//    • Worked: a green check mark next to the button, solid for about 3 seconds, then it dissolves (5 s in all).
//    • Did not work: a red cross, same timing, and the reason in small red text under the button.
//    • A trial run (AUTOASSIGN_DRY_RUN is on in automation.env) also shows the check mark, with a grey note:
//      the run happened but nothing was saved.
//    • After a run the map is refreshed WITHOUT reloading the page (see refreshMap): the new pitches appear at once,
//      the chosen date/time and length filters stay.
//
//  How it saves
//    POST to mappa.php with form_action = engine_run and the CSRF token (data-csrf of #engineBox).
//    mappa.php checks the token and runs app/actions/run_engine.php, which answers JSON {success, message?, dryRun?}.
//
//  Self-contained on purpose (same reason as mappa_freeze.js): a change in mappa.js cannot break it.
//  No inline handlers, no inline styles (CSP): the look is switched by CSS classes; text with textContent.
// ============================================================

document.addEventListener('DOMContentLoaded', () => {
    const box     = document.getElementById('engineBox');
    const button  = document.getElementById('engineRun');
    const result  = document.getElementById('engineResult');
    const message = document.getElementById('engineMessage');
    if (!box || !button || !result || !message) return;

    const csrf = box.dataset.csrf || '';
    let hideTimer = null;

    /** Small text under the button. kind: '' (neutral) or 'error' (red). */
    function say(text, kind) {
        message.textContent = text;
        message.classList.toggle('engine-message--error', kind === 'error');
    }

    /**
     * Fetch the page again, take the reservations out of it and hand them to the map.
     * mappa.php builds the data from the database on every load, so the HTML that comes back already holds the
     * allocation the run has just saved. We read only #pitchDataStore from it; the rest of the page is ignored, so
     * nothing the manager is doing here (open panel, typed form, chosen date) is touched.
     * The map listens to the 'mappa:data' event (mappa.js). A failure here does not turn the check mark into a
     * cross: the run itself worked, only the picture is old.
     */
    function refreshMap() {
        return fetch('mappa.php', {credentials: 'same-origin'})
            .then(res => res.text())
            .then(html => {
                const fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('pitchDataStore');
                if (!fresh || !fresh.dataset.pitches) {
                    throw new Error('dati della mappa non trovati (sessione scaduta?)');
                }
                const data = JSON.parse(fresh.dataset.pitches);
                const store = document.getElementById('pitchDataStore');
                if (store) store.dataset.pitches = fresh.dataset.pitches;   // keep the page's own copy consistent
                document.dispatchEvent(new CustomEvent('mappa:data', {detail: data}));
            })
            .catch(err => {
                console.error('[mappa_engine] refresh:', err);
                say('Giro eseguito, ma la mappa non si è aggiornata: ricaricare la pagina.', 'error');
            });
    }

    /**
     * Show the check mark or the cross next to the button for 5 seconds.
     * The fade itself is a CSS animation (.engine-result--show, 5 s: solid, then dissolving).
     * Removing the class, forcing a reflow (reading offsetWidth) and adding it again restarts the animation
     * when the manager clicks again before the previous mark has gone.
     */
    function flash(ok) {
        clearTimeout(hideTimer);
        result.classList.remove('engine-result--show', 'engine-result--ok', 'engine-result--fail');
        void result.offsetWidth;   // reflow: without it the browser would merge the remove and the add
        result.textContent = ok ? '✓' : '✗';   // ✓  ✗
        result.setAttribute('aria-label', ok ? 'Eseguito' : 'Non riuscito');
        result.classList.add('engine-result--show', ok ? 'engine-result--ok' : 'engine-result--fail');
        // After the animation (5 s) take the mark away completely, so it is not left invisible in the page.
        hideTimer = setTimeout(() => {
            result.classList.remove('engine-result--show', 'engine-result--ok', 'engine-result--fail');
            result.textContent = '';
        }, 5000);
    }

    button.addEventListener('click', () => {
        button.disabled = true;
        say('', '');

        const body = new FormData();
        body.append('form_action', 'engine_run');
        body.append('csrf_token', csrf);

        fetch('mappa.php', {method: 'POST', body})
            .then(res => res.json().catch(() => {
                // Not JSON: usually the session expired and the server sent the login page.
                throw new Error('Risposta non valida dal server (sessione scaduta?). Ricaricare la pagina.');
            }))
            .then(data => {
                if (!data.success) throw new Error(data.message || 'Operazione non riuscita.');
                flash(true);
                if (data.dryRun) {
                    say('Giro di prova: nulla è stato salvato (AUTOASSIGN_DRY_RUN).', '');
                    return;   // nothing changed in the database: no need to redraw the map
                }
                return refreshMap();
            })
            .catch(err => {
                console.error('[mappa_engine]', err);
                flash(false);
                say(err.message, 'error');
            })
            .finally(() => { button.disabled = false; });
    });
});
