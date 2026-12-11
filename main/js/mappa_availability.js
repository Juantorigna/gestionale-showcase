'use strict';

// ============================================================
//  mappa_availability.js — "Disponibilità" panel of the map page  v2.0
//
//  What it shows (all for the date/time of the map's picker, the only time source of this file)
//    One row per pitch length with the number of pitches of that length a vehicle arriving at the date/time
//    chosen in the picker could actually use.
//
//  Rule: a pitch counts only if it is free for the WHOLE stay
//    Any vehicle stays at least 24 hours, so the pitch must be free from the chosen moment to 24 h later:
//      • the map must show it free (data-pitch-state "free" or "upcoming-next-day", set by mappa.js);
//      • no other reservation may start inside the 24 h (a guest arriving tomorrow at 10:00 blocks a vehicle
//        arriving today at 17:00);
//      • no freeze may be in force at any minute of the 24 h (e.g. Sunday 08:30-14:15 blocks a vehicle arriving
//        Saturday 17:00, because it would have to leave before 08:30).
//    The freeze rules are not repeated here: mappa_freeze.js sends its list and its inForceAt() function in the
//    event "mappa:freezes" (again whenever the list changes), and this file only calls it.
//
//  Each pitch also gets data-available="true"/"false"; mappa.js reads it to highlight only the really available
//  pitches of the lengths ticked in the filter (it calls filterPitches() again after every update).
//
//  Keeping in step: a MutationObserver watches data-pitch-state / data-frozen on the pitches, so the panel redraws
//  when the date/time changes, after "Alloca piazzole", or when a freeze is added or removed. It never writes to
//  the pitches. Depends on PITCH_CONFIG, pitches and parseItalianDateTime from mappa.js (loaded first).
//  No inline handlers, no inline styles (CSP): the look is switched by CSS classes; text with textContent.
// ============================================================

document.addEventListener('DOMContentLoaded', () => {
    const panel  = document.getElementById('availability');
    const map    = document.getElementById('campingMap');
    const picker = document.getElementById('dateTimePicker');
    if (!panel || !map || typeof PITCH_CONFIG !== 'object') return;

    const body   = panel.querySelector('tbody');
    const moment = document.getElementById('availabilityMoment');

    const STAY_MS     = 24 * 60 * 60 * 1000;
    const FREE_STATES = new Set(['free', 'upcoming-next-day']);

    // Lengths that exist (shortest first) and how many pitches each has.
    const totals = new Map();
    for (const length of Object.values(PITCH_CONFIG)) totals.set(length, (totals.get(length) || 0) + 1);
    const LENGTHS = [...totals.keys()].sort((a, b) => a - b);

    // Freezes: first the list written by PHP, then whatever mappa_freeze.js announces (see scheduleRender below).
    let freezes   = [];
    let inForceAt = () => false;
    try {
        freezes = JSON.parse((document.getElementById('freezeStore') || {dataset: {}}).dataset.freezes || '[]');
    } catch (e) {
        console.error('[mappa_availability] freezes unreadable:', e);
    }
    document.addEventListener('mappa:freezes', event => {
        freezes   = event.detail.freezes;
        inForceAt = event.detail.inForceAt;
        scheduleRender();
    });

    /** Pitch numbers with a freeze in force at any minute of [from, from + 24 h). */
    function frozenDuringStay(from) {
        const found  = new Set();
        const live   = freezes.filter(f => !f.expired);
        const target = new Set(live.map(f => f.pitch));
        const end    = from.getTime() + STAY_MS;
        for (let t = from.getTime(); t < end && found.size < target.size; t += 60000) {
            const at = new Date(t);
            for (const f of live) {
                if (!found.has(f.pitch) && inForceAt(f, at)) found.add(f.pitch);
            }
        }
        return found;
    }

    /** Does a reservation of this pitch start inside [from, from + 24 h)? */
    function reservationInStay(pitchNum, from) {
        const end = from.getTime() + STAY_MS;
        return ((pitches[pitchNum] || {}).reservations || []).some(r => {
            if (!r || !r.arrival) return false;
            const arrival = parseItalianDateTime(r.arrival).getTime();
            return arrival >= from.getTime() && arrival < end;
        });
    }

    function render() {
        // The ONLY time source is the date/time picker of the map. Empty picker: nothing to compute.
        if (!picker || !picker.value) {
            body.replaceChildren();
            if (moment) moment.textContent = '—';
            for (const num of Object.keys(PITCH_CONFIG)) {
                const el = document.getElementById(`pitch-${num}`);
                if (el) delete el.dataset.available;
            }
            filterPitches();
            return;
        }
        const from   = new Date(picker.value);
        const frozen = frozenDuringStay(from);
        const counts = new Map(LENGTHS.map(len => [len, 0]));

        for (const [num, length] of Object.entries(PITCH_CONFIG)) {
            const el = document.getElementById(`pitch-${num}`);
            if (!el) continue;
            const available = FREE_STATES.has(el.dataset.pitchState || 'free')
                && el.dataset.frozen !== 'true'
                && !frozen.has(Number(num))
                && !reservationInStay(num, from);
            // Leave the verdict on the pitch for mappa.js (the length-filter highlight). data-available is not
            // in the observer's attributeFilter, so writing it does not trigger another render.
            el.dataset.available = available ? 'true' : 'false';
            if (available) counts.set(length, counts.get(length) + 1);
        }
        // Repaint the yellow highlight now that the verdicts are up to date (filterPitches is in mappa.js).
        filterPitches();

        body.replaceChildren(...LENGTHS.map(len => {
            const n  = counts.get(len);
            const tr = document.createElement('tr');
            tr.className = n === 0 ? 'avail-row avail-row--none' : (n <= 2 ? 'avail-row avail-row--few' : 'avail-row');

            const th = document.createElement('th');
            th.scope = 'row';
            th.textContent = `${String(len).replace('.', ',')} m`;

            const td = document.createElement('td');
            td.textContent = String(n);

            tr.append(th, td);
            return tr;
        }));

        if (moment) {
            moment.textContent = from.toLocaleString('it-IT', {
                day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
            });
        }
    }

    // One change of date/time rewrites up to 49 attributes; requestAnimationFrame groups them into one redraw.
    let scheduled = false;
    function scheduleRender() {
        if (scheduled) return;
        scheduled = true;
        requestAnimationFrame(() => { scheduled = false; render(); });
    }

    new MutationObserver(scheduleRender).observe(map, {
        subtree: true,
        attributes: true,
        attributeFilter: ['data-pitch-state', 'data-frozen'],
    });
    if (picker) picker.addEventListener('change', scheduleRender);

    // Last on purpose: the answer calls scheduleRender(), which needs the variables declared above.
    document.dispatchEvent(new Event('mappa:freezes-request'));
    render();
});
