'use strict';



// ============================================================

//  mappa.js — Campsite pitch map  v4.1

//

//  Data source:

//    #pitchDataStore[data-pitches]  – JSON object set by mappa.php,

//    keyed by pitch number (string), value = array of reservation

//    objects { name, arrival, departure, plate, lunghezza,

//    corrente, occupied }.

//    Dates are in Italian format: dd/mm/yyyy HH:MM

//

//  State is communicated to CSS via data-pitch-state attribute:

//    "free"              – unoccupied

//    "arriving-today"    – guest arriving later today (green)

//    "departing-today"   – departing today              (orange)

//    "departing-tomorrow"– departing tomorrow           (red)

//    "departing-two"     – departing in two days        (pink)

//    "departing-late"    – departing in 3+ days         (blue)

//    "upcoming-next-day" – arriving tomorrow (striped)

//    "overlap"           – booking conflict             (purple)

//

//  Refreshing without a page reload: whoever has newer data (mappa_engine.js, after "Alloca piazzole") fires

//    document.dispatchEvent(new CustomEvent('mappa:data', {detail: <same JSON object as data-pitches>}))

//  and the map redraws itself for the date/time and length filters already chosen.

//

//  No inline event handlers (onclick/onsubmit) anywhere.

//  No inline style manipulation — CSS handles all colours.

// ============================================================



// ── Static pitch configuration: pitch number → length (m) ──

const PITCH_CONFIG = {

     1: 9,    2: 9,    3: 9,    4: 6.5,  5: 7.5,

     6: 6.5,  7: 5.5,  8: 6.5,  9: 7.5, 10: 7,

    11: 5.5, 12: 7.5, 13: 7,   14: 9,   15: 9,

    16: 9,   17: 9,   18: 6,   19: 7.5, 20: 6,

    21: 6.8, 22: 6.5, 23: 7,   24: 5.5, 25: 7.5,

    26: 7,   27: 9,   28: 9,   29: 9,   30: 9,

    31: 7.5, 32: 6.5, 33: 5.5, 34: 6.8, 35: 7,

    36: 7,   37: 5.5, 38: 7.5, 39: 7,   40: 7.5,

    41: 7.5, 42: 5.5, 43: 7.5, 44: 7.5, 45: 7,

    46: 7,   47: 5.5, 48: 7,   49: 7

};



// pitches is populated inside DOMContentLoaded once the data attribute is readable.

const pitches = {};



// ── Boot ─────────────────────────────────────────────────────

document.addEventListener('DOMContentLoaded', () => {



    // Read pitch data from the data attribute — no inline script required.

    const store   = document.getElementById('pitchDataStore');

    const rawJson = store ? store.dataset.pitches : '{}';

    let pitchData = {};

    try {

        pitchData = JSON.parse(rawJson);

    } catch (e) {

        console.error('[mappa] Failed to parse pitch data:', e);

    }



    loadPitchData(pitchData);



    bindNavButtons();

    initCampingMap();

    bindTopRowPitchClicks();



    bindClientInfoDismiss();



    // Attach listeners BEFORE setDateTimePickerToNow() fires its change event,

    // otherwise the initial occupancy update is silently dropped.

    document.getElementById('dateTimePicker')

        .addEventListener('change', onDateTimeChange);

    document.querySelectorAll('#lengthFilter input[type="checkbox"]')

        .forEach(cb => cb.addEventListener('change', filterPitches));



    setDateTimePickerToNow(); // fires change → onDateTimeChange → updateOccupancyForDateTime

});



/** Build the working pitches map { [num]: { length, reservations[] } } from the data object of the server. */

function loadPitchData(pitchData) {

    for (const [num, length] of Object.entries(PITCH_CONFIG)) {

        pitches[num] = {

            length,

            reservations: Array.isArray(pitchData[num]) ? pitchData[num] : [],

        };

    }

}



// Fresh data arrived (see the header): replace the reservations and repaint for the moment already selected.

// Nothing else is touched: the picked date/time, the length filters and the page position stay as they are.

document.addEventListener('mappa:data', event => {

    const data = event.detail;

    if (!data || typeof data !== 'object') return;

    loadPitchData(data);

    onDateTimeChange();   // re-runs updateOccupancyForDateTime for the picker's value, then the length filter

    const panel = document.getElementById('clientInfo');

    if (panel) panel.hidden = true;   // the open client card could describe a reservation that has just moved

});



// ── Navigation ───────────────────────────────────────────────

function bindNavButtons() {

    document.querySelectorAll('button[data-href]').forEach(btn => {

        btn.addEventListener('click', () => {

            location.href = btn.dataset.href;

        });

    });

}



// ── Datetime picker ──────────────────────────────────────────

function setDateTimePickerToNow() {

    const picker = document.getElementById('dateTimePicker');

    if (!picker) return;

    const now = new Date();

    // Format as local YYYY-MM-DDTHH:MM

    const Y   = now.getFullYear();

    const M   = String(now.getMonth() + 1).padStart(2, '0');

    const D   = String(now.getDate()).padStart(2, '0');

    const h   = String(now.getHours()).padStart(2, '0');

    const m   = String(now.getMinutes()).padStart(2, '0');

    picker.value = `${Y}-${M}-${D}T${h}:${m}`;

    picker.dispatchEvent(new Event('change'));

}



function onDateTimeChange() {

    const picker = document.getElementById('dateTimePicker');

    if (!picker || !picker.value) return;

    updateOccupancyForDateTime(new Date(picker.value));

}



// ── Map initialisation ───────────────────────────────────────

function initCampingMap() {

    // Clear any existing column content (safe to call multiple times)

    document.querySelectorAll('.column').forEach(col => { col.innerHTML = ''; });



    // Column layout: [columnId, start, end]

    // When start < end  → ascending  (top-to-bottom)

    // When start > end  → descending (top-to-bottom, values decrease)

    const layout = [

        ['column1',  1,  4],

        ['column2', 13,  5],

        ['column3', 14, 17],

        ['column4', 26, 18],

        ['column5', 27, 30],

        ['column6', 39, 31],

        ['column7', 44, 40],

    ];



    for (const [colId, start, end] of layout) {

        const col  = document.getElementById(colId);

        const step = start <= end ? 1 : -1;

        for (let i = start; i !== end + step; i += step) {

            col.appendChild(createPitchElement(i));

        }

    }

}



function createPitchElement(number) {

    const el = document.createElement('div');

    el.className   = 'pitch';

    el.id          = `pitch-${number}`;

    el.dataset.pitch = String(number);

    el.dataset.pitchState = 'free';

    el.textContent = String(number);

    el.addEventListener('click', () => showClientInfo(number));

    return el;

}



function bindTopRowPitchClicks() {

    document.querySelectorAll('.top-pitch').forEach(el => {

        const num = parseInt(el.dataset.pitch, 10);

        if (!isNaN(num)) {

            el.addEventListener('click', () => showClientInfo(num));

        }

    });

}



// ── Date helpers ─────────────────────────────────────────────

/**

 * Parse an Italian date string "dd/mm/yyyy HH:MM" → Date.

 * Returns the current date as fallback if the string is invalid.

 */

function parseItalianDateTime(str) {

    if (typeof str !== 'string' || str.trim() === '') return new Date();

    const [datePart, timePart] = str.split(' ');

    if (!datePart || !timePart) return new Date();

    const [d, m, y] = datePart.split('/').map(Number);

    const [h, min]  = timePart.split(':').map(Number);

    if ([d, m, y, h, min].some(isNaN)) return new Date();

    return new Date(y, m - 1, d, h, min);

}



function isSameDay(a, b) {

    return a.getFullYear() === b.getFullYear() &&

           a.getMonth()    === b.getMonth()    &&

           a.getDate()     === b.getDate();

}



function daysBetween(earlier, later) {

    const msPerDay  = 1000 * 60 * 60 * 24;

    const d1 = new Date(earlier); d1.setHours(0, 0, 0, 0);

    const d2 = new Date(later);   d2.setHours(0, 0, 0, 0);

    return Math.round((d2 - d1) / msPerDay);   // round absorbs ±1 h DST shift

}



// ── Occupancy update ─────────────────────────────────────────

function updateOccupancyForDateTime(selectedDT) {

    for (const num of Object.keys(pitches)) {

        const el = document.getElementById(`pitch-${num}`);

        if (!el) continue;



        const reservations = pitches[num].reservations.filter(

            r => r && r.arrival && r.departure

        );



        // ── Overlap detection ────────────────────────────────

        const sorted = [...reservations].sort(

            (a, b) => parseItalianDateTime(a.arrival) - parseItalianDateTime(b.arrival)

        );

        let overlapFound = false;

        for (let i = 0; i < sorted.length - 1; i++) {

            if (parseItalianDateTime(sorted[i].departure) > parseItalianDateTime(sorted[i + 1].arrival)) {

                overlapFound = true;

                console.error(

                    `[mappa] Sovrapposizione su piazzola ${num}: ` +

                    `"${sorted[i].name}" vs "${sorted[i + 1].name}"`

                );

                break;

            }

        }



        if (overlapFound) {

            setPitchState(el, 'overlap', num, 'ERRORE');

            continue;

        }



        // ── Determine current state ──────────────────────────

        let state    = 'free';

        let label    = num;

        let resolved = false;



        for (const res of sorted) {

            if (resolved) break;

            const arrival   = parseItalianDateTime(res.arrival);

            const departure = parseItalianDateTime(res.departure);



            // Green: selected time is on arrival day but before the actual arrival hour

            const arrivalDayStart = new Date(arrival);

            arrivalDayStart.setHours(0, 0, 0, 0);



            if (selectedDT >= arrivalDayStart && selectedDT < arrival) {

                state    = 'arriving-today';

                label    = res.name || num;

                resolved = true;

                continue;

            }



            // Occupied / booked states: within [arrival, departure)

            // Applies to both checked-in guests (registrati) and

            // reservations (prenotazioni) so the map always reflects

            // the realistic occupancy picture for the selected datetime.

            if (selectedDT >= arrival && selectedDT < departure) {

                const daysLeft = daysBetween(selectedDT, departure);

                if (isSameDay(selectedDT, departure)) {

                    state = 'departing-today';

                } else if (daysLeft === 1) {

                    state = 'departing-tomorrow';

                } else if (daysLeft === 2) {

                    state = 'departing-two';

                } else {

                    state = 'departing-late';

                }

                label    = res.name || num;

                resolved = true;

            }

        }



        // Striped: free now but a reservation starts tomorrow

        if (!resolved) {

            const tomorrow      = new Date(selectedDT);

            tomorrow.setDate(tomorrow.getDate() + 1);

            tomorrow.setHours(0, 0, 0, 0);

            const tomorrowEnd   = new Date(tomorrow);

            tomorrowEnd.setHours(23, 59, 59, 999);



            for (const res of sorted) {

                const arrival   = parseItalianDateTime(res.arrival);

                const departure = parseItalianDateTime(res.departure);

                if (arrival >= tomorrow && arrival <= tomorrowEnd && departure >= tomorrow) {

                    state    = 'upcoming-next-day';

                    label    = num;   // show pitch number, not guest name

                    resolved = true;

                    break;

                }

            }

        }



        setPitchState(el, state, num, label);

    }



    filterPitches();

}



/** Apply a state to a pitch element: update data-pitch-state + text label. */

function setPitchState(el, state, pitchNum, label) {

    el.dataset.pitchState = state;

    renderPitchLabel(el, label);

    // Remove the highlight class so filterPitches can reapply cleanly

    el.classList.remove('pitch--highlight');

}



/**

 * Render a label inside a pitch element.

 * - Numbers (pitch numbers): single centred text node.

 * - Names: each space-separated word on its own line via <span>,

 *   so CSS can use a bigger font while keeping text contained.

 */

function renderPitchLabel(el, label) {

    const str   = String(label);

    const parts = str.trim().split(/\s+/);



    // Numeric label (pitch number or 'ERRORE') — plain text, no styling needed

    if (!isNaN(Number(str)) || str === 'ERRORE') {

        el.textContent = str;

        return;

    }



    // Name label — always use spans so .pitch-name-part font rules apply,

    // even when the name is a single word (e.g. "Piero").

    el.innerHTML = parts

        .map(p => `<span class="pitch-name-part">${escHtml(p)}</span>`)

        .join('');

}



// ── Length filter ────────────────────────────────────────────

function filterPitches() {

    const selectedLengths = Array.from(

        document.querySelectorAll('#lengthFilter input[type="checkbox"]:checked')

    ).map(cb => parseFloat(cb.value));



    const FREE_STATES = new Set(['free', 'upcoming-next-day']);

    let freeCount = 0;



    for (const num of Object.keys(pitches)) {

        const el = document.getElementById(`pitch-${num}`);

        if (!el) continue;



        const state  = el.dataset.pitchState || 'free';

        const length = pitches[num].length;

        const isFree = FREE_STATES.has(state);



        // Count free pitches (regardless of length filter)

        if (isFree) freeCount++;



        // Highlight only pitches that are REALLY available AND match one of the selected lengths.
        // "Really available" is decided by mappa_availability.js (free for the whole 24 h stay: no freeze,
        // no reservation starting inside it) and left on the pitch as data-available="true". It is read here
        // so the highlight and the "Piazzole disponibili" panel always agree. The counter above is unchanged.

        el.classList.toggle(

            'pitch--highlight',

            el.dataset.available === 'true' && selectedLengths.length > 0 && selectedLengths.includes(length)

        );

    }



    document.getElementById('freePitchCount').textContent = String(freeCount);

}



// ── Client info panel ────────────────────────────────────────

// Close the panel when the user clicks anywhere that is not a pitch or the panel itself.

// One listener on the whole document (not on the map): "somewhere else" includes the empty

// space around the map, and a single listener does not need re-binding when pitches are redrawn.

// A click on a pitch is skipped here because the pitch's own handler (showClientInfo) has just

// opened or refreshed the panel; closing it in the same click would make it flash and vanish.

function bindClientInfoDismiss() {

    document.addEventListener('click', event => {

        const panel = document.getElementById('clientInfo');

        if (!panel || panel.hidden) return;

        if (event.target.closest('.pitch') || event.target.closest('#clientInfo')) return;

        panel.hidden = true;

    });

}



function showClientInfo(pitchNumber) {

    const panel     = document.getElementById('clientInfo');

    const picker    = document.getElementById('dateTimePicker');

    const selectedDT = picker && picker.value ? new Date(picker.value) : new Date();

    const el        = document.getElementById(`pitch-${pitchNumber}`);

    const state     = el ? (el.dataset.pitchState || 'free') : 'free';



    panel.innerHTML = '';



    const reservations = (pitches[pitchNumber]?.reservations ?? []).filter(

        r => r && r.arrival && r.departure

    );



    // ── Overlap ──────────────────────────────────────────────

if (state === 'overlap') {

    const sorted = [...reservations].sort(

        (a, b) => parseItalianDateTime(a.arrival) - parseItalianDateTime(b.arrival)

    );



    const conflictingPairs = [];

    for (let i = 0; i < sorted.length - 1; i++) {

        if (parseItalianDateTime(sorted[i].departure) > parseItalianDateTime(sorted[i + 1].arrival)) {

            conflictingPairs.push([sorted[i], sorted[i + 1]]);

        }

    }



    const pairsHtml = conflictingPairs.map(([a, b]) => `

        <div class="res-info res-info--overlap">

            <div class="overlap-guest">

                <strong>1°:</strong> ${escHtml(a.name)}<br>

                <strong>Arrivo:</strong> ${escHtml(a.arrival)}<br>

                <strong>Uscita:</strong> ${escHtml(a.departure)}<br>

                <strong>Targa:</strong> ${escHtml(a.plate)}

            </div>

            <div class="overlap-guest">

                <strong>2°:</strong> ${escHtml(b.name)}<br>

                <strong>Arrivo:</strong> ${escHtml(b.arrival)}<br>

                <strong>Uscita:</strong> ${escHtml(b.departure)}<br>

                <strong>Targa:</strong> ${escHtml(b.plate)}

            </div>

        </div>

    `).join('');



    panel.innerHTML = `

        <strong>⚠ Sovrapposizione prenotazioni rilevata</strong>

        ${pairsHtml}

    `;

    panel.hidden = false;

    return;

}



    // ── Arriving tomorrow (striped) ──────────────────────────

    if (state === 'upcoming-next-day') {

        const tomorrow    = new Date(selectedDT);

        tomorrow.setDate(tomorrow.getDate() + 1);

        tomorrow.setHours(0, 0, 0, 0);

        const tomorrowEnd = new Date(tomorrow);

        tomorrowEnd.setHours(23, 59, 59, 999);



        const nextRes = reservations

            .filter(r => r.arrival && r.departure)

            .sort((a, b) => parseItalianDateTime(a.arrival) - parseItalianDateTime(b.arrival))

            .find(r => {

                const arr = parseItalianDateTime(r.arrival);

                return arr >= tomorrow && arr <= tomorrowEnd;

            });



        panel.innerHTML = nextRes

            ? `<div class="res-info">

                   <strong>Occupata domani</strong><br>

                   <strong>Nome:</strong> ${escHtml(nextRes.name)}<br>

                   <strong>Arrivo:</strong> ${escHtml(nextRes.arrival)}<br>

                   <strong>Uscita:</strong> ${escHtml(nextRes.departure)}

               </div>`

            : '<em>Occupata domani</em>';

        panel.hidden = false;

        return;

    }



    // ── Active reservation / current occupant ────────────────

    const relevant = reservations.filter(r => {

        const arr  = parseItalianDateTime(r.arrival);

        const dep  = parseItalianDateTime(r.departure);

        const arrDayStart = new Date(arr);

        arrDayStart.setHours(0, 0, 0, 0);

        return (selectedDT >= arrDayStart && selectedDT < arr) ||

               (selectedDT >= arr         && selectedDT < dep);

    });



    if (relevant.length > 0) {

        panel.innerHTML = relevant.map(r => `

            <div class="res-info">

                <strong>Nome:</strong> ${escHtml(r.name)}<br>

                <strong>Arrivo:</strong> ${escHtml(r.arrival)}<br>

                <strong>Uscita:</strong> ${escHtml(r.departure)}<br>

                <strong>Targa:</strong> ${escHtml(r.plate)}<br>

                <strong>Corrente:</strong> ${r.corrente !== null ? escHtml(String(r.corrente)) : 'N/D'}<br>

                <strong>Lunghezza:</strong> ${escHtml(String(r.lunghezza))} m

            </div>

        `).join('');

    } else {

        panel.innerHTML = '<em>Libera</em>';

    }



    panel.hidden = false;

}



// ── Utility ──────────────────────────────────────────────────

/** Minimal HTML-escape to avoid XSS from DB data rendered into innerHTML. */

function escHtml(str) {

    return String(str)

        .replace(/&/g, '&amp;')

        .replace(/</g, '&lt;')

        .replace(/>/g, '&gt;')

        .replace(/"/g, '&quot;')

        .replace(/'/g, '&#39;');

}