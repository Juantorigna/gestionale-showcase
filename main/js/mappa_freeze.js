'use strict';

// ============================================================
//  mappa_freeze.js — Sidebar "Piazzole escluse" of the map page  v4.1
//
//  What it does
//    • Shows the list of frozen pitches and lets the manager add or remove them.
//      Several pitches can be frozen in one go (checkbox grid). A pitch can carry
//      SEVERAL rules at once (for example "until removed" plus "every Sunday
//      08:30-14:15"): the grid never blocks it, it shows red for one rule and a
//      red/orange diagonal for several; a blue ring marks what is selected.
//      A frozen pitch is kept out of the automatic assignment for a period
//      (see app/includes/pitch_freeze.php). Every freeze EMPTIES the pitch: the engine moves
//      the reservations that overlap the period to other pitches (all of them, whatever their dates,
//      for "until removed") and may move some back once it is reactivated, only if that improves things.
//    • "Ripeti ogni settimana": the freeze applies only on chosen weekdays, all day or between two
//      times (e.g. every Sunday 08:30-14:15). Such a pitch is kept EMPTY in those hours: the engine
//      moves a guest who is there. The server expands it (pitch_freeze.php); this file only collects
//      the fields, lists the entry and tells the map tooltip whether it is in force at the chosen moment.
//    • Clicking a pitch on the map fills the form with that pitch and the
//      dates of its occupant, so a client placed by hand can be frozen in
//      two clicks.
//    • Tags frozen pitches on the map with data-frozen="true" and a hover
//      tooltip (the note) for the date and time chosen in the map's picker.
//      No visual style is attached: the map looks the same as before.
//
//  Where the data comes from
//    #freezeStore   data-freezes  JSON list written by mappa.php
//                   data-csrf     the session's CSRF token
//    #pitchDataStore  data-pitches  the reservations per pitch (also used by mappa.js)
//
//    • Bulk reactivation: click rows of the list to select them (they turn blue; click again to
//      deselect). "Riattiva selezionate" asks ONE confirmation with a short summary, then sends all
//      the ids in ONE request.
//
//  How it saves
//    POST to mappa.php with form_action = freeze_add | freeze_remove and the
//    CSRF token. mappa.php checks the token and runs the matching file in
//    app/actions/, which answers with JSON { success, message?, freezes? }.
//    freeze_remove takes `id` (one entry) or `ids[]` (several, removed together).
//
//  Self-contained on purpose: it does not call functions of mappa.js, so a
//  change there cannot break this sidebar, and the other way round.
//  No inline handlers, no inline styles (CSP). User text is written with
//  textContent, never innerHTML, so a note cannot inject markup.
// ============================================================

document.addEventListener('DOMContentLoaded', () => {
    const store = document.getElementById('freezeStore');
    if (!store) return;

    // ── Elements ─────────────────────────────────────────────
    const toggleBtn  = document.getElementById('freezeToggle');
    const panel      = document.getElementById('freezePanel');
    const countEl    = document.getElementById('freezeCount');
    const form       = document.getElementById('freezeForm');
    const pickerBox     = document.getElementById('freezePicker');
    const pickerSummary = document.getElementById('freezePickerSummary');
    const pickerClear   = document.getElementById('freezePickerClear');
    const pitchBoxes    = [...form.querySelectorAll('input[name="pitches[]"]')];
    const fromInput  = document.getElementById('freezeFrom');
    const toInput    = document.getElementById('freezeTo');
    const foreverCb  = document.getElementById('freezeForever');
    const repeatCb   = document.getElementById('freezeRepeat');
    const repeatBox  = document.getElementById('freezeRepeatBox');
    const dayBoxes   = [...form.querySelectorAll('input[name="weekdays[]"]')];
    const allDayCb   = document.getElementById('freezeAllDay');
    const hoursBox   = document.getElementById('freezeHours');
    const timeFrom   = document.getElementById('freezeTimeFrom');
    const timeTo     = document.getElementById('freezeTimeTo');
    const noteInput  = document.getElementById('freezeNote');
    const submitBtn  = document.getElementById('freezeSubmit');
    const messageEl  = document.getElementById('freezeMessage');
    const listEl     = document.getElementById('freezeList');
    const bulkBox    = document.getElementById('freezeBulk');
    const selectAllBtn = document.getElementById('freezeSelectAll');
    const bulkBtn    = document.getElementById('freezeBulkRemove');
    const picker     = document.getElementById('dateTimePicker');

    const csrf = store.dataset.csrf || '';
    let freezes = parseJson(store.dataset.freezes, []);

    // Ids of the list rows the manager has selected (clicked, shown in blue). It is kept HERE and not
    // read back from the page because render() throws the rows away and rebuilds them: the Set
    // survives, the rows are redrawn from it. A Set holds each id at most once and answers has() instantly.
    const selectedIds = new Set();
    let pitchData = parseJson(
        (document.getElementById('pitchDataStore') || {dataset: {}}).dataset.pitches, {}
    );
    // After an extra engine run the map gets fresh data (see mappa.js): keep this copy in step for the form prefill.
    document.addEventListener('mappa:data', event => { pitchData = event.detail || {}; });

    // ── Small helpers ────────────────────────────────────────
    function parseJson(text, fallback) {
        try {
            const value = JSON.parse(text);
            return value ?? fallback;
        } catch (e) {
            console.error('[mappa_freeze] bad JSON:', e);
            return fallback;
        }
    }

    const pad = n => String(n).padStart(2, '0');

    /** "2030-07-05" -> "05/07/2030" */
    function fmtDate(iso) {
        const [y, m, d] = iso.split('-');
        return `${d}/${m}/${y}`;
    }

    /** "05/07/2030 14:00" (format used by mappa.php) -> "2030-07-05"; '' if unreadable. */
    function italianToIsoDate(str) {
        const match = /^(\d{2})\/(\d{2})\/(\d{4})/.exec(String(str || ''));
        return match ? `${match[3]}-${match[2]}-${match[1]}` : '';
    }

    /** "05/07/2030 14:00" -> Date (local time); null if unreadable. */
    function italianToDate(str) {
        const match = /^(\d{2})\/(\d{2})\/(\d{4}) (\d{2}):(\d{2})/.exec(String(str || ''));
        if (!match) return null;
        return new Date(+match[3], +match[2] - 1, +match[1], +match[4], +match[5]);
    }

    /** ISO date + n days, computed in UTC so daylight-saving changes cannot shift it. */
    function addDays(iso, n) {
        const [y, m, d] = iso.split('-').map(Number);
        const t = new Date(Date.UTC(y, m - 1, d + n));
        return `${t.getUTCFullYear()}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}`;
    }

    const DAY_NAMES = ['', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab', 'dom'];   // ISO weekday 1 = Monday ... 7 = Sunday

    /** {days: [7], start: '08:30', end: '14:15'} -> "ogni dom, dalle 08:30 alle 14:15" */
    function describeRepeat(repeat) {
        const days = `ogni ${repeat.days.map(d => DAY_NAMES[d]).join(', ')}`;
        return repeat.start === null ? `${days}, tutto il giorno` : `${days}, dalle ${repeat.start} alle ${repeat.end}`;
    }

    /** One rule as a sentence: "ogni dom, dalle 08:30 alle 14:15, dal 30/10/2026, fino a riattivazione". */
    function describeFreeze(f) {
        const rule = f.repeat ? `${describeRepeat(f.repeat)}, ` : '';
        const period = f.to === null ? 'fino a riattivazione' : `al ${fmtDate(f.to)} (escluso)`;
        return `${rule}dal ${fmtDate(f.from)}, ${period}`;
    }

    /** The moment chosen in the map's picker (or now). */
    function selectedMoment() {
        return picker && picker.value ? new Date(picker.value) : new Date();
    }

    function isoDateOf(date) {
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    }

    function say(text, isError) {
        messageEl.textContent = text;
        messageEl.classList.toggle('freeze-message--error', Boolean(isError));
    }

    // ── Pitch picker (several pitches at once) ───────────────
    /** Pitch numbers currently ticked. */
    function selectedPitches() {
        return pitchBoxes.filter(b => b.checked).map(b => Number(b.value));
    }

    /** Text on the closed dropdown: what is selected, in a few words. */
    function updatePickerSummary() {
        const chosen = selectedPitches();
        if (chosen.length === 0) {
            pickerSummary.textContent = 'Scegli le piazzole';
        } else if (chosen.length <= 6) {
            pickerSummary.textContent = `${chosen.length === 1 ? 'Piazzola' : 'Piazzole'}: ${chosen.join(', ')}`;
        } else {
            pickerSummary.textContent = `${chosen.length} piazzole selezionate`;
        }
    }

    /**
     * Show, on every pitch of the grid, how many freezing rules it already has (expired ones do not count):
     *   data-rules="none"   no rule         grey
     *   data-rules="one"    one rule        red
     *   data-rules="multi"  two or more     red and orange, split along a diagonal
     * Nothing is disabled: a second rule on the same pitch is allowed and layers on the first (the engine
     * closes the pitch whenever ANY of its rules is in force). All 49 pitches behave the same, 45-49 included: they
     * are kept out of the assignment by permanent freezes made here, not by the code. The hover text lists the rules.
     */
    function syncPickerOptions() {
        const rulesOf = new Map();   // pitch -> [freeze, ...]
        for (const f of freezes) {
            if (f.expired) continue;
            if (!rulesOf.has(f.pitch)) rulesOf.set(f.pitch, []);
            rulesOf.get(f.pitch).push(f);
        }
        for (const box of pitchBoxes) {
            const label = box.closest('.freeze-opt');
            if (!label) continue;
            const rules = rulesOf.get(Number(box.value)) || [];
            label.dataset.rules = rules.length === 0 ? 'none' : (rules.length === 1 ? 'one' : 'multi');
            if (rules.length === 0) {
                label.removeAttribute('title');
            } else {
                label.title = (rules.length === 1 ? '1 regola:' : `${rules.length} regole:`)
                    + rules.map(f => `\n- ${describeFreeze(f)}${f.note ? ` (${f.note})` : ''}`).join('');
            }
        }
        updatePickerSummary();
    }

    pitchBoxes.forEach(b => b.addEventListener('change', updatePickerSummary));
    pickerClear.addEventListener('click', () => {
        pitchBoxes.forEach(b => { b.checked = false; });
        updatePickerSummary();
    });

    // ── Panel open / close ───────────────────────────────────
    toggleBtn.addEventListener('click', () => {
        const opening = panel.hidden;
        panel.hidden = !opening;
        toggleBtn.setAttribute('aria-expanded', String(opening));
    });

    // ── List ─────────────────────────────────────────────────
    function render() {
        listEl.textContent = '';

        // Forget ids that no longer exist (removed here or from another tab): otherwise the
        // counter on the bulk button would count rows that are not on screen.
        const liveIds = new Set(freezes.map(f => f.id));
        for (const id of [...selectedIds]) {
            if (!liveIds.has(id)) selectedIds.delete(id);
        }

        const sorted = [...freezes].sort((a, b) =>
            a.pitch - b.pitch || a.from.localeCompare(b.from));

        if (sorted.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'freeze-empty';
            empty.textContent = 'Nessuna piazzola esclusa.';
            listEl.appendChild(empty);
        }

        for (const f of sorted) {
            const li = document.createElement('li');
            li.className = 'freeze-item' + (f.expired ? ' freeze-item--expired' : '');

            // The whole row is the selection control: click it and it turns blue (CSS, through the
            // class set by markSelected). role/aria-selected/tabindex give the same to keyboard and
            // screen-reader users: Tab to the row, Space or Enter to select it.
            li.setAttribute('role', 'option');
            li.tabIndex = 0;
            markSelected(li, selectedIds.has(f.id));
            li.addEventListener('click', event => {
                if (event.target.closest('button')) return;   // "Riattiva" / "Elimina" keep their own job
                toggleSelected(f.id, li);
            });
            li.addEventListener('keydown', event => {
                if (event.target !== li || (event.key !== ' ' && event.key !== 'Enter')) return;
                event.preventDefault();   // Space would otherwise scroll the sidebar
                toggleSelected(f.id, li);
            });

            const text = document.createElement('div');
            text.className = 'freeze-item-text';

            const title = document.createElement('strong');
            title.textContent = `Piazzola ${f.pitch}`;

            const period = document.createElement('span');
            period.textContent = f.to === null
                ? ` dal ${fmtDate(f.from)}, fino a riattivazione`
                : ` dal ${fmtDate(f.from)} al ${fmtDate(f.to)} (escluso)`;

            text.append(title);
            if (f.repeat) {
                // The weekly rule first: it is what the manager wants to read at a glance.
                const rule = document.createElement('span');
                rule.className = 'freeze-item-repeat';
                rule.textContent = ` ${describeRepeat(f.repeat)}`;
                text.append(rule);
            }
            text.append(period);

            if (f.expired) {
                const badge = document.createElement('em');
                badge.className = 'freeze-badge';
                badge.textContent = ' scaduta';
                text.appendChild(badge);
            }
            if (f.note) {
                const note = document.createElement('div');
                note.className = 'freeze-item-note';
                note.textContent = f.note;
                text.appendChild(note);
            }

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'freeze-remove';
            remove.textContent = f.expired ? 'Elimina' : 'Riattiva';
            remove.addEventListener('click', () => removeFreeze(f, remove));

            li.append(text, remove);
            listEl.appendChild(li);
        }

        countEl.textContent = String(freezes.filter(f => !f.expired).length);
        syncBulkBar();
        syncPickerOptions();
        markMap();
        publishFreezes();
    }

    /**
     * Tell the other scripts of the page (mappa_availability.js) what the current list is.
     * render() runs at start and after every add/remove, so this is sent exactly when the list changes.
     * The detail carries inForceAt too, so the other file asks THIS file whether a rule is in force
     * and the rule is written in one place only.
     */
    function publishFreezes() {
        document.dispatchEvent(new CustomEvent('mappa:freezes', {detail: {freezes, inForceAt}}));
    }
    // A script that starts after this one missed the first announcement: it asks, and gets the list again.
    document.addEventListener('mappa:freezes-request', publishFreezes);

    // ── Selecting rows ───────────────────────────────────────
    /** Show a row as selected (blue) or not. The colour itself lives in mappa.css, on .freeze-item--selected. */
    function markSelected(li, selected) {
        li.classList.toggle('freeze-item--selected', selected);
        li.setAttribute('aria-selected', String(selected));
    }

    /** Flip one row: update the Set (the truth), the row's look, and the bulk bar. No full redraw, so the list does not jump. */
    function toggleSelected(id, li) {
        const selected = !selectedIds.has(id);
        if (selected) selectedIds.add(id); else selectedIds.delete(id);
        markSelected(li, selected);
        syncBulkBar();
    }

    // ── Bulk bar: "Seleziona tutte" + "Riattiva selezionate" ──
    /** Bring the bar in line with the Set: counter, enabled state, label of the select-all link. */
    function syncBulkBar() {
        const total = freezes.length;
        const picked = selectedIds.size;

        bulkBox.hidden = total === 0;                       // nothing to select: hide the bar
        bulkBtn.disabled = picked === 0;                    // nothing selected: nothing to do
        bulkBtn.textContent = picked === 0 ? 'Riattiva selezionate' : `Riattiva selezionate (${picked})`;
        selectAllBtn.textContent = total > 0 && picked === total ? 'Deseleziona tutte' : 'Seleziona tutte';
    }

    selectAllBtn.addEventListener('click', () => {
        const everythingSelected = selectedIds.size === freezes.length;
        selectedIds.clear();
        if (!everythingSelected) freezes.forEach(f => selectedIds.add(f.id));
        render();   // redraw the rows so they follow the Set
    });

    bulkBtn.addEventListener('click', removeSelected);

    // ── Marks on the map ─────────────────────────────────────
    /**
     * Is freeze f in force at moment t? The period is [from 00:00, to 00:00). A weekly entry is in force
     * only on its weekdays and, when it has hours, from `start` (included) to `end` (excluded).
     */
    function inForceAt(f, t) {
        const start = new Date(`${f.from}T00:00:00`);
        if (t < start) return false;
        if (f.to !== null && t >= new Date(`${f.to}T00:00:00`)) return false;
        if (!f.repeat) return true;

        const isoDay = ((t.getDay() + 6) % 7) + 1;   // JS: 0 = Sunday ... 6 = Saturday  ->  ISO: 1 = Monday ... 7 = Sunday
        if (!f.repeat.days.includes(isoDay)) return false;
        if (f.repeat.start === null) return true;
        const hhmm = `${pad(t.getHours())}:${pad(t.getMinutes())}`;
        return hhmm >= f.repeat.start && hhmm < f.repeat.end;   // 'HH:MM' strings compare like times
    }

    function markMap() {
        const t = selectedMoment();
        const frozenNow = new Map();   // pitch -> tooltip text
        for (const f of freezes) {
            if (!inForceAt(f, t)) continue;
            const rule = f.repeat ? ` (${describeRepeat(f.repeat)})` : '';
            frozenNow.set(f.pitch, `${rule}${f.note ? `: ${f.note}` : ''}`);
        }

        document.querySelectorAll('.pitch').forEach(el => {
            const pitch = Number(el.dataset.pitch);
            if (frozenNow.has(pitch)) {
                el.dataset.frozen = 'true';
                el.title = 'Esclusa dall\'automatismo' + frozenNow.get(pitch);
            } else {
                delete el.dataset.frozen;
                el.removeAttribute('title');
            }
        });
    }

    if (picker) picker.addEventListener('change', markMap);

    // ── Click on a pitch: prefill the form ───────────────────
    const map = document.getElementById('campingMap');
    if (map) {
        map.addEventListener('click', event => {
            const pitchEl = event.target.closest('.pitch');
            if (!pitchEl) return;
            prefillFromPitch(Number(pitchEl.dataset.pitch));
        });
    }

    function prefillFromPitch(pitch) {
        if (!Number.isInteger(pitch)) return;

        const box = pitchBoxes.find(b => Number(b.value) === pitch);
        if (!box) return;   // not one of the 49 pitches of the picker
        // A click on the map selects exactly that pitch (tick more in the picker if needed).
        pitchBoxes.forEach(b => { b.checked = false; });
        box.checked = true;
        updatePickerSummary();

        // Occupant: the first stay on this pitch that has not ended at the chosen moment.
        const t = selectedMoment();
        const stays = (Array.isArray(pitchData[pitch]) ? pitchData[pitch] : [])
            .map(r => ({r, arrival: italianToDate(r.arrival), departure: italianToDate(r.departure)}))
            .filter(s => s.arrival && s.departure && s.departure > t)
            .sort((a, b) => a.arrival - b.arrival);

        let from, to, note = '';
        if (stays.length > 0) {
            const s = stays[0];
            from = italianToIsoDate(s.r.arrival);
            to   = italianToIsoDate(s.r.departure);
            if (to <= from) to = addDays(from, 1);   // same-day stay: the period must still be one day long
            note = s.r.name || '';
        } else {
            from = isoDateOf(t);
            to   = '';
        }

        fromInput.value = from;
        toInput.value   = to;
        foreverCb.checked = false;
        toInput.disabled  = false;
        repeatCb.checked  = false;   // a client placed by hand is a one-off freeze, not a weekly one
        syncRepeatUi();
        noteInput.value   = note;
        say(stays.length > 0
            ? `Modulo compilato con il soggiorno di ${note || 'questa piazzola'}. Controllare le date e confermare.`
            : `Piazzola ${pitch} libera: scegliere il periodo.`, false);
    }

    // ── Form ─────────────────────────────────────────────────
    /**
     * Open the calendar from a click ANYWHERE on a date field. By default only the small icon on the
     * right opens it; a click on the text just selects a day/month/year segment for typing.
     * showPicker() opens the browser's own calendar. A click on the icon already opens it natively, so we
     * skip that area (the right 32 px) to avoid asking twice. Typing still works: the field keeps focus.
     * try/catch: very old browsers lack showPicker(), and it throws if the field cannot show one.
     */
    [fromInput, toInput].forEach(input => {
        input.addEventListener('click', event => {
            if (event.offsetX > input.clientWidth - 32) return;
            try { input.showPicker(); } catch (e) { /* no picker available: the field stays a typed field */ }
        });
    });

    foreverCb.addEventListener('change', () => {
        toInput.disabled = foreverCb.checked;
        if (foreverCb.checked) toInput.value = '';
    });

    /** Show the weekday and hour fields only when they apply. */
    function syncRepeatUi() {
        repeatBox.hidden = !repeatCb.checked;
        hoursBox.hidden  = allDayCb.checked;
    }
    repeatCb.addEventListener('change', syncRepeatUi);
    allDayCb.addEventListener('change', syncRepeatUi);
    syncRepeatUi();

    form.addEventListener('submit', event => {
        event.preventDefault();

        // The browser already checks the required dates; these checks give a clear message
        // for the rules it cannot know. The server repeats every check: this is only comfort.
        const chosen = selectedPitches();
        if (chosen.length === 0) {
            say('Scegliere almeno una piazzola.', true);
            return;
        }
        if (!foreverCb.checked && toInput.value !== '' && toInput.value <= fromInput.value) {
            say('La data di fine deve essere successiva a quella di inizio.', true);
            return;
        }
        if (!foreverCb.checked && toInput.value === '') {
            say('Indicare la data di fine oppure "Fino a riattivazione".', true);
            return;
        }
        const chosenDays = dayBoxes.filter(b => b.checked).map(b => b.value);
        if (repeatCb.checked) {
            if (chosenDays.length === 0) {
                say('Scegliere almeno un giorno della settimana.', true);
                return;
            }
            if (!allDayCb.checked) {
                if (timeFrom.value === '' || timeTo.value === '') {
                    say('Indicare l\'orario di inizio e di fine, oppure "Tutto il giorno".', true);
                    return;
                }
                if (timeTo.value <= timeFrom.value) {
                    say('L\'orario di fine deve essere successivo a quello di inizio.', true);
                    return;
                }
            }
        }

        const body = new FormData();
        body.append('form_action', 'freeze_add');
        body.append('csrf_token', csrf);
        chosen.forEach(p => body.append('pitches[]', String(p)));   // PHP reads this as an array
        body.append('from', fromInput.value);
        if (foreverCb.checked) {
            body.append('forever', '1');
        } else {
            body.append('to', toInput.value);
        }
        body.append('note', noteInput.value);
        if (repeatCb.checked) {
            body.append('repeat', '1');
            chosenDays.forEach(d => body.append('weekdays[]', d));
            if (allDayCb.checked) {
                body.append('all_day', '1');
            } else {
                body.append('time_from', timeFrom.value);
                body.append('time_to', timeTo.value);
            }
        }

        send(body, submitBtn, data => {
            form.reset();
            syncRepeatUi();   // reset() restores the defaults: repeat off, "Tutto il giorno" on
            toInput.disabled = false;
            pickerBox.open = false;   // fold the dropdown back: the summary shows the (now empty) choice
            say(chosen.length === 1
                ? `Piazzola ${chosen[0]} esclusa dall'automatismo.`
                : `Piazzole ${chosen.join(', ')} escluse dall'automatismo.`, false);
            freezes = data.freezes;
            render();   // also refreshes the picker: the new rules colour their chips
        });
    });

    function removeFreeze(f, button) {
        const what = f.expired ? 'eliminare questa esclusione scaduta' : `riattivare la piazzola ${f.pitch}`;
        if (!window.confirm(`Confermi di ${what}?`)) return;

        const body = new FormData();
        body.append('form_action', 'freeze_remove');
        body.append('csrf_token', csrf);
        body.append('id', f.id);

        send(body, button, data => {
            say(f.expired ? 'Esclusione eliminata.' : `Piazzola ${f.pitch} riattivata.`, false);
            freezes = data.freezes;
            render();
        });
    }

    /** Longest list of entries the confirmation window spells out; the rest is summarised as "… e altre N". */
    const SUMMARY_MAX_LINES = 10;

    /** One summary line: "- Piazzola 32: ogni dom, dalle 08:30 alle 14:15, dal 30/10/2026, fino a riattivazione (Mormoni)". */
    function summaryLine(f) {
        return `- Piazzola ${f.pitch}: ${describeFreeze(f)}${f.note ? ` (${f.note})` : ''}`;
    }

    /**
     * Reactivate every ticked entry after ONE confirmation.
     *
     * Active entries are "riattivate"; expired ones (the row button says "Elimina") are only
     * cleaned out of the list, so the summary names them separately. One request carries all
     * the ids: the server removes them together (unfreeze_pitch.php), so the result is
     * all-or-nothing instead of N separate saves that could stop halfway.
     */
    function removeSelected() {
        // Rebuild the chosen entries from the Set, in the same order as the list on screen.
        const chosen = freezes
            .filter(f => selectedIds.has(f.id))
            .sort((a, b) => a.pitch - b.pitch || a.from.localeCompare(b.from));
        if (chosen.length === 0) return;

        const active  = chosen.filter(f => !f.expired);
        const expired = chosen.filter(f => f.expired);

        // Build the message as an array of lines and join with "\n" at the end: window.confirm()
        // shows plain text only, a "\n" is the only way to get a line break in it.
        const lines = [];
        if (active.length > 0) {
            lines.push(`Riattivare ${active.length === 1 ? '1 esclusione' : `${active.length} esclusioni`}?`);
        }
        if (expired.length > 0) {
            lines.push(`${active.length > 0 ? 'Eliminare anche' : 'Eliminare'} ${expired.length === 1 ? '1 esclusione scaduta' : `${expired.length} esclusioni scadute`}?`);
        }
        lines.push('');

        // Active first, then expired; cut the list after SUMMARY_MAX_LINES so the window stays short.
        const detail = [...active, ...expired];
        detail.slice(0, SUMMARY_MAX_LINES).forEach(f => lines.push(summaryLine(f)));
        if (detail.length > SUMMARY_MAX_LINES) {
            lines.push(`… e altre ${detail.length - SUMMARY_MAX_LINES}`);
        }

        if (!window.confirm(lines.join('\n'))) return;

        const body = new FormData();
        body.append('form_action', 'freeze_remove');
        body.append('csrf_token', csrf);
        chosen.forEach(f => body.append('ids[]', f.id));   // PHP reads this as an array, like pitches[]

        send(body, bulkBtn, data => {
            const n = Number.isInteger(data.removed) ? data.removed : chosen.length;
            say(n === 1 ? '1 esclusione riattivata.' : `${n} esclusioni riattivate.`, false);
            freezes = data.freezes;
            render();   // drops the removed ids from selectedIds and redraws the list
        });
    }

    /** POST to mappa.php and hand the JSON to onSuccess; show the server's message otherwise. */
    function send(body, button, onSuccess) {
        button.disabled = true;
        say('Salvataggio…', false);

        fetch('mappa.php', {method: 'POST', body})
            .then(res => res.json().catch(() => {
                // Not JSON: usually the session expired and the server sent the login page.
                throw new Error('Risposta non valida dal server (sessione scaduta?). Ricaricare la pagina.');
            }))
            .then(data => {
                if (!data.success) throw new Error(data.message || 'Operazione non riuscita.');
                onSuccess(data);
            })
            .catch(err => {
                console.error('[mappa_freeze]', err);
                say(err.message, true);
            })
            .finally(() => {
                button.disabled = false;
                // `button.disabled = false` also re-enables the bulk button that render() had just
                // disabled (nothing is selected any more). Re-sync the bar so it tells the truth.
                syncBulkBar();
            });
    }

    render();
});
