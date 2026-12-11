'use strict';

// ============================================================
//  bUI.js — Blocco Date configuration form logic
//  Location : main/js/bUI.js
//  Version  : 4.2
//
//  Zero inline handlers — everything bound here after DOMContentLoaded.
//  Visibility toggled via el.hidden (DOM attribute), never via
//  element.style writes, satisfying strict CSP (style-src 'self').
// ============================================================

// ── State ─────────────────────────────────────────────────
let currentDate        = new Date();
let selectedDate       = new Date();
let activeField        = '';
let hasUserMadeSelection = false;
let loadedData         = {};   // the HAND-MADE blocks: the only thing this page edits and sends back
let autoData           = {};   // the engine's blocks: shown read-only, never sent back

// Read configuration injected by PHP via <meta> tags
const CSRF_TOKEN     = document.querySelector('meta[name="csrf-token"]').content;
const CONFIG_READ_URL = document.querySelector('meta[name="config-read-url"]').content;

// ============================================================
//  Boot
// ============================================================
document.addEventListener('DOMContentLoaded', () => {
    bindDateInputs();
    bindMonthNavigation();
    bindClosePickerButton();
    bindAddButtons();
    bindRemoveEntries();
    bindFormSubmit();
    bindBackButton();
    initDropdown();
    bindLengthTimeToggle();
    loadConfig();
});

// ============================================================
//  Navigation
// ============================================================
function bindBackButton() {
    document.getElementById('backBtn').addEventListener('click', () => {
        location.href = 'prenotati_interfaccia.php';
    });
}

// ============================================================
//  Load existing config from bUI.php?data=1
//  The answer has two parts: { manual: {...}, auto: {...} }.
//  Only "manual" goes into loadedData, so a save can never turn
//  an automatic block into a hand-made one.
// ============================================================
function loadConfig() {
    fetch(CONFIG_READ_URL)
        .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        })
        .then(response => {
            var data = response.manual || {};
            autoData = response.auto || {};
            // Normalise malformed arrivalTimeRestrictions
            if (!data.arrivalTimeRestrictions || Array.isArray(data.arrivalTimeRestrictions)) {
                data.arrivalTimeRestrictions = {};
            }
            // What the manager deleted from the automatic blocks: the engine never writes those again.
            data.autoDismissed = data.autoDismissed || {};
            ['dates', 'hours', 'lengths'].forEach(function (k) {
                if (!Array.isArray(data.autoDismissed[k])) data.autoDismissed[k] = [];
            });
            loadedData = data;
            renderAllDisplays();
        })
        .catch(err => console.error('Errore caricamento configurazione:', err));
}

// ============================================================
//  Render all JSON displays above inputs
// ============================================================
function renderAllDisplays() {
    // Disabled arrival dates
    renderList('displayDisabledArrival', loadedData.arrivalDisabledDates || [], 'disabledArrival');

    // Disabled departure dates
    renderList('displayDisabledDeparture', loadedData.departureDisabledDates || [], 'disabledDeparture');

    // Reception hours
    if (loadedData.globalAvailability) {
        renderScalar(
            'displayReceptionHours',
            loadedData.globalAvailability.start + ' → ' + loadedData.globalAvailability.end,
            'receptionHours'
        );
    } else {
        clearDisplay('displayReceptionHours');
    }

    // Arrival time restrictions — flatten to array of strings
    const atrArr = [];
    for (const [d, ranges] of Object.entries(loadedData.arrivalTimeRestrictions || {})) {
        ranges.forEach(function (r) {
            atrArr.push(d + ' ' + r.start + ' → ' + r.end);
        });
    }
    renderList('displayArrivalRestrictions', atrArr, 'arrivalRestrictions');

    // Length restrictions
    var lrArr = (loadedData.lengthRestrictions || []).map(formatLengthEntry);
    renderList('displayLengthRestrictions', lrArr, 'lengthRestrictions');

    renderAutoBlocks();
}

/**
 * Automatic blocks, written by the engine. Each line has a remove button like the hand-made ones:
 * removing it takes the block off the list and records it in loadedData.autoDismissed, which is saved
 * with "Conferma modifiche"; from then on the engine does not write that block again. Length entries
 * that differ only by length (the engine writes one per length option) are shown as one line and
 * removed together.
 */
var autoItems = [];

/**
 * The hours in which a client CAN book, for a length rule blocked until $endTime (the end of its window).
 * The form refuses a stay that is on site at any moment of the window, so on that date an arrival is accepted only
 * from the window's end until reception closes (globalAvailability.end, set above in this page). Without a saved
 * closing time only the start is shown; a window that ends after closing leaves no hour.
 */
function bookableSpan(endTime) {
    var ga = loadedData && loadedData.globalAvailability;
    if (!ga || !ga.end) return 'dalle ' + endTime;
    if (endTime > ga.end) return 'nessun orario';   // 'HH:MM' strings compare in time order
    return endTime + '\u2013' + ga.end;
}

function buildAutoItems() {
    var items = [];
    (autoData.arrivalDisabledDates || []).forEach(function (d) {
        items.push({ text: d + ' | esaurito (tutte le lunghezze)', kind: 'date', date: d });
    });

    // Arrival hours chosen by the engine for a day on which guests are still leaving: one range, every length.
    var times = autoData.arrivalTimeRestrictions || {};
    Object.keys(times).forEach(function (d) {
        var ranges = times[d].map(function (r) { return r.start + '\u2013' + r.end; }).join(', ');
        // When the engine moved the manager's own range forward, say what the manager's was (the original is kept by the engine).
        var floor = (autoData.arrivalFloors || {})[d];
        var was = floor && JSON.stringify(floor) !== JSON.stringify(times[d]) ? ' — tuo orario precedente: ' + floor.map(function (r) { return r.start + '\u2013' + r.end; }).join(', ') : '';
        items.push({ text: d + ' | arrivi solo ' + ranges + ' (tutte le lunghezze)' + was, kind: 'hours', date: d });
    });

    var groups = {};
    var order  = [];
    // A rule with startTime/endTime blocks only that part of the day (the engine writes one for a length class that
    // opens later than the others, e.g. 08:30-11:30); without times it blocks the whole day. The two kinds are
    // different lines, so the window is part of the grouping key.
    (autoData.lengthRestrictions || []).forEach(function (r) {
        var timed = !!(r.startTime && r.endTime);
        var key = r.startDate + ' \u2192 ' + r.endDate + (timed ? ' (' + r.startTime + '\u2013' + r.endTime + ')' : '');
        if (!groups[key]) {
            groups[key] = { startDate: r.startDate, endDate: r.endDate, startTime: timed ? r.startTime : null, endTime: timed ? r.endTime : null, lengths: [] };
            order.push(key);
        }
        groups[key].lengths.push(r.length);
    });
    order.forEach(function (key) {
        var g = groups[key];
        // The text shows the hours in which clients CAN book, not the blocked window kept in the grouping key.
        var label = g.startDate + ' \u2192 ' + g.endDate + (g.startTime ? ' (' + bookableSpan(g.endTime) + ')' : '');
        items.push({ text: label + ' | ' + g.lengths.join(', ') + ' m', kind: 'lengths', startDate: g.startDate, endDate: g.endDate,
                     startTime: g.startTime, endTime: g.endTime, lengths: g.lengths });
    });

    return items;
}

function renderAutoBlocks() {
    var el = document.getElementById('displayAutoBlocks');
    if (!el) return;

    autoItems = buildAutoItems();
    if (autoItems.length === 0) {
        el.innerHTML = '<div class="json-entry"><span>Nessun blocco automatico.</span></div>';
        return;
    }
    var html = autoItems.map(function (item, i) {
        return '<div class="json-entry">' +
            '<span>' + escapeHtml(item.text) + '</span>' +
            '<button type="button" class="remove-entry" data-field="autoBlock" data-index="' + i + '">&#10060;</button>' +
            '</div>';
    }).join('');
    if (autoData.updatedAt) {
        html += '<div class="json-entry"><span>Ultimo aggiornamento: ' + escapeHtml(autoData.updatedAt) + '</span></div>';
    }
    el.innerHTML = html;
}

/** The manager deleted one automatic line: hide it now, remember it for the save (and for the engine). */
function dismissAutoBlock(item) {
    if (!item) return;
    var dismissed = loadedData.autoDismissed;

    if (item.kind === 'date') {
        if (dismissed.dates.indexOf(item.date) === -1) dismissed.dates.push(item.date);
        autoData.arrivalDisabledDates = (autoData.arrivalDisabledDates || []).filter(function (d) { return d !== item.date; });
    } else if (item.kind === 'hours') {
        if (dismissed.hours.indexOf(item.date) === -1) dismissed.hours.push(item.date);
        if (autoData.arrivalTimeRestrictions) delete autoData.arrivalTimeRestrictions[item.date];
        if (autoData.arrivalFloors) delete autoData.arrivalFloors[item.date];
    } else if (item.kind === 'lengths') {
        // A timed line is remembered WITH its hours: the engine then stops writing a timed rule for that length and
        // dates, and leaves the whole-day blocks alone (and the other way round).
        item.lengths.forEach(function (length) {
            var entry = { startDate: item.startDate, endDate: item.endDate, length: length };
            if (item.startTime && item.endTime) {
                entry.startTime = item.startTime;
                entry.endTime   = item.endTime;
            }
            dismissed.lengths.push(entry);
        });
        autoData.lengthRestrictions = (autoData.lengthRestrictions || []).filter(function (r) {
            var sameWindow = (r.startTime || null) === (item.startTime || null) && (r.endTime || null) === (item.endTime || null);
            return !(sameWindow && r.startDate === item.startDate && r.endDate === item.endDate && item.lengths.indexOf(r.length) !== -1);
        });
    }
    renderAutoBlocks();
}

/** Format a single length restriction for display */
function formatLengthEntry(r) {
    var s = r.startDate + ' → ' + r.endDate + ' | ' + r.length + ' m';
    if (r.startTime && r.endTime) {
        s += ' (' + r.startTime + '–' + r.endTime + ')';
    }
    return s;
}

// ── Display helpers ───────────────────────────────────────

function renderList(containerId, items, field) {
    var el = document.getElementById(containerId);
    if (!el) return;

    if (!items || items.length === 0) {
        el.innerHTML = '';
        return;
    }

    el.innerHTML = items.map(function (text, i) {
        return '<div class="json-entry">' +
            '<span>' + escapeHtml(text) + '</span>' +
            '<button type="button" class="remove-entry" data-field="' + field + '" data-index="' + i + '">&#10060;</button>' +
            '</div>';
    }).join('');
}

function renderScalar(containerId, text, field) {
    var el = document.getElementById(containerId);
    if (!el) return;

    el.innerHTML =
        '<div class="json-entry">' +
        '<span>' + escapeHtml(text) + '</span>' +
        '<button type="button" class="remove-entry" data-field="' + field + '" data-index="0">&#10060;</button>' +
        '</div>';
}

function clearDisplay(containerId) {
    var el = document.getElementById(containerId);
    if (el) el.innerHTML = '';
}

function escapeHtml(str) {
    var div = document.createElement('div');
    div.appendChild(document.createTextNode(str));
    return div.innerHTML;
}


// ============================================================
//  Date input click → open picker
// ============================================================
var DATE_FIELDS = [
    'disabledArrival',
    'disabledDeparture',
    'receptionHours',
    'receptionHoursEnd',
    'arrivalRestrictions',
    'arrivalRestrictions2',
    'lengthRestrictionsStart',
    'lengthRestrictionsEnd',
    'lengthTimeStart',
    'lengthTimeEnd'
];

function bindDateInputs() {
    DATE_FIELDS.forEach(function (id) {
        var el = document.getElementById(id);
        if (el) {
            el.addEventListener('click', function () {
                showDatePicker(id);
            });
        }
    });
}

// ============================================================
//  Date picker — field-type classification
// ============================================================
var DATE_ONLY_FIELDS = [
    'disabledArrival',
    'disabledDeparture',
    'lengthRestrictionsStart',
    'lengthRestrictionsEnd'
];

var TIME_ONLY_FIELDS = [
    'receptionHours',
    'receptionHoursEnd',
    'lengthTimeStart',
    'lengthTimeEnd'
];

// Everything else: date + time (arrivalRestrictions, arrivalRestrictions2)

function isDateOnly(field) {
    return DATE_ONLY_FIELDS.indexOf(field) !== -1;
}

function isTimeOnly(field) {
    return TIME_ONLY_FIELDS.indexOf(field) !== -1;
}

// ============================================================
//  Show / hide picker
// ============================================================
function showDatePicker(field) {
    activeField = field;
    hasUserMadeSelection = false;

    var inputEl      = document.getElementById(field);
    var existingVal  = inputEl.value;
    var parsed       = existingVal ? parseDateFromInput(existingVal, field) : null;

    selectedDate = parsed || new Date();
    currentDate  = new Date(selectedDate);

    // Reset time for date-only fields
    if (isDateOnly(field)) {
        selectedDate.setHours(0, 0, 0, 0);
    }

    // Show modal
    document.getElementById('datePicker').hidden        = false;
    document.getElementById('datePickerBackdrop').hidden = false;

    var calendarEl  = document.getElementById('calendar');
    var timePickerEl = document.getElementById('timePicker');

    if (isDateOnly(field)) {
        calendarEl.hidden   = false;
        timePickerEl.hidden = true;
        populateCalendar(currentDate);
    } else if (isTimeOnly(field)) {
        calendarEl.hidden   = true;
        timePickerEl.hidden = false;
        populateTimePicker();
        highlightSelectedTime();
    } else {
        calendarEl.hidden   = false;
        timePickerEl.hidden = false;
        populateCalendar(currentDate);
        populateTimePicker();
        highlightSelectedTime();
    }
}

function hideDatePicker() {
    document.getElementById('datePicker').hidden        = true;
    document.getElementById('datePickerBackdrop').hidden = true;
}

// ============================================================
//  Close picker button
// ============================================================
function bindClosePickerButton() {
    document.getElementById('closeDatePicker').addEventListener('click', function () {
        if (!hasUserMadeSelection) {
            document.getElementById('pickerWarning').hidden = false;
            return; // keep picker open
        }
        document.getElementById('pickerWarning').hidden = true;
        updateInputField();
        hideDatePicker();
    });

    // Also close on backdrop click
    document.getElementById('datePickerBackdrop').addEventListener('click', function () {
        document.getElementById('pickerWarning').hidden = true;
        hideDatePicker();
    });
}

// ============================================================
//  Month navigation
// ============================================================
function bindMonthNavigation() {
    document.querySelectorAll('#datePicker button[data-month-change]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var change = parseInt(btn.getAttribute('data-month-change'), 10);
            currentDate.setMonth(currentDate.getMonth() + change);
            populateCalendar(currentDate);
        });
    });
}

// ============================================================
//  Calendar
// ============================================================
function populateCalendar(date) {
    var body  = document.getElementById('calendarBody');
    body.innerHTML = '';

    document.getElementById('currentMonthYear').textContent =
        date.toLocaleString('it-IT', { month: 'long' }) + ' ' + date.getFullYear();

    var firstDay    = new Date(date.getFullYear(), date.getMonth(), 1).getDay();
    var daysInMonth = new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate();
    var cellIndex   = 1;

    for (var row = 0; row < 6; row++) {
        var tr = body.insertRow();
        for (var col = 0; col < 7; col++) {
            var td = tr.insertCell();
            if ((row === 0 && col < firstDay) || cellIndex > daysInMonth) {
                td.innerHTML = '';
            } else {
                td.textContent = cellIndex;
                if (
                    selectedDate.getDate()     === cellIndex &&
                    selectedDate.getMonth()    === date.getMonth() &&
                    selectedDate.getFullYear() === date.getFullYear()
                ) {
                    td.classList.add('selected');
                }
                td.addEventListener('click', (function (d) {
                    return function () { selectCalendarDate(d); };
                })(cellIndex));
                cellIndex++;
            }
        }
    }
}

function selectCalendarDate(day) {
    var newDate = new Date(
        currentDate.getFullYear(),
        currentDate.getMonth(),
        day,
        selectedDate.getHours(),
        selectedDate.getMinutes()
    );
    if (isNaN(newDate.getTime())) return;
    selectedDate = newDate;
    hasUserMadeSelection = true;
    populateCalendar(currentDate);
    updateInputField();
}

// ============================================================
//  Time picker
// ============================================================
function populateTimePicker() {
    var hourPicker   = document.getElementById('hourPicker');
    var minutePicker = document.getElementById('minutePicker');
    hourPicker.innerHTML   = '';
    minutePicker.innerHTML = '';

    for (var h = 8; h < 22; h++) {
        var hDiv       = document.createElement('div');
        hDiv.textContent = pad(h);
        hDiv.className   = 'time-item' + (selectedDate.getHours() === h ? ' selected' : '');
        hDiv.addEventListener('click', (function (v) {
            return function () { selectTime(v, true); };
        })(h));
        hourPicker.appendChild(hDiv);
    }

    for (var m = 0; m < 60; m += 15) {
        var mDiv       = document.createElement('div');
        mDiv.textContent = pad(m);
        mDiv.className   = 'time-item' + (selectedDate.getMinutes() === m ? ' selected' : '');
        mDiv.addEventListener('click', (function (v) {
            return function () { selectTime(v, false); };
        })(m));
        minutePicker.appendChild(mDiv);
    }
}

function selectTime(value, isHour) {
    var hours   = selectedDate.getHours();
    var minutes = selectedDate.getMinutes();
    if (isHour) hours = value; else minutes = value;

    selectedDate = new Date(
        selectedDate.getFullYear(),
        selectedDate.getMonth(),
        selectedDate.getDate(),
        hours,
        minutes
    );
    hasUserMadeSelection = true;
    highlightSelectedTime();
    updateInputField();
}

function highlightSelectedTime() {
    document.querySelectorAll('#hourPicker .time-item').forEach(function (div) {
        var val = parseInt(div.textContent, 10);
        div.classList.toggle('selected', val === selectedDate.getHours());
    });
    document.querySelectorAll('#minutePicker .time-item').forEach(function (div) {
        var val = parseInt(div.textContent, 10);
        div.classList.toggle('selected', val === selectedDate.getMinutes());
    });
}

// ============================================================
//  Update input field with formatted value
// ============================================================
function updateInputField() {
    if (!selectedDate || isNaN(selectedDate.getTime())) return;

    var day   = pad(selectedDate.getDate());
    var month = pad(selectedDate.getMonth() + 1);
    var year  = selectedDate.getFullYear();
    var hours = pad(selectedDate.getHours());
    var mins  = pad(selectedDate.getMinutes());

    var formatted;

    if (isDateOnly(activeField)) {
        formatted = day + '/' + month + '/' + year;
    } else if (isTimeOnly(activeField)) {
        formatted = hours + ':' + mins;
    } else {
        formatted = day + '/' + month + '/' + year + ' ' + hours + ':' + mins;
    }

    document.getElementById(activeField).value = formatted;

    // The hours of a length rule make sense for ONE day only: show or hide the clock now that a date changed.
    if (activeField === 'lengthRestrictionsStart' || activeField === 'lengthRestrictionsEnd') {
        syncLengthTimeToggle();
    }
}

// ============================================================
//  Parse input value back to Date
// ============================================================
function parseDateFromInput(value, field) {
    if (isTimeOnly(field)) {
        // HH:MM
        var tp = value.match(/^(\d{2}):(\d{2})$/);
        if (!tp) return null;
        var now = new Date();
        return new Date(now.getFullYear(), now.getMonth(), now.getDate(), parseInt(tp[1], 10), parseInt(tp[2], 10));
    }

    if (isDateOnly(field)) {
        // DD/MM/YYYY
        var dp = value.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
        if (!dp) return null;
        return new Date(parseInt(dp[3], 10), parseInt(dp[2], 10) - 1, parseInt(dp[1], 10));
    }

    // DD/MM/YYYY HH:MM
    var parts = value.match(/^(\d{2})\/(\d{2})\/(\d{4}) (\d{2}):(\d{2})$/);
    if (!parts) return null;
    return new Date(
        parseInt(parts[3], 10),
        parseInt(parts[2], 10) - 1,
        parseInt(parts[1], 10),
        parseInt(parts[4], 10),
        parseInt(parts[5], 10)
    );
}

// ============================================================
//  Add buttons
// ============================================================
function bindAddButtons() {
    document.querySelectorAll('.add-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = btn.getAttribute('data-target');
            handleAdd(target);
        });
    });
}

function handleAdd(target) {
    switch (target) {

        case 'disabledArrival': {
            var val = document.getElementById('disabledArrival').value.trim();
            if (!val) return alert('Seleziona una data valida.');
            loadedData.arrivalDisabledDates = loadedData.arrivalDisabledDates || [];
            if (loadedData.arrivalDisabledDates.indexOf(val) === -1) {
                loadedData.arrivalDisabledDates.push(val);
            }
            renderList('displayDisabledArrival', loadedData.arrivalDisabledDates, 'disabledArrival');
            document.getElementById('disabledArrival').value = '';
            break;
        }

        case 'disabledDeparture': {
            var val = document.getElementById('disabledDeparture').value.trim();
            if (!val) return alert('Seleziona una data valida.');
            loadedData.departureDisabledDates = loadedData.departureDisabledDates || [];
            if (loadedData.departureDisabledDates.indexOf(val) === -1) {
                loadedData.departureDisabledDates.push(val);
            }
            renderList('displayDisabledDeparture', loadedData.departureDisabledDates, 'disabledDeparture');
            document.getElementById('disabledDeparture').value = '';
            break;
        }

        case 'receptionHours': {
            var start = document.getElementById('receptionHours').value.trim();
            var end   = document.getElementById('receptionHoursEnd').value.trim();
            if (!start || !end) return alert('Seleziona orario inizio e fine.');
            loadedData.globalAvailability = { start: start, end: end };
            renderScalar('displayReceptionHours', start + ' → ' + end, 'receptionHours');
            document.getElementById('receptionHours').value    = '';
            document.getElementById('receptionHoursEnd').value = '';
            break;
        }

        case 'arrivalRestrictions': {
            var v1 = document.getElementById('arrivalRestrictions').value.trim();
            var v2 = document.getElementById('arrivalRestrictions2').value.trim();
            if (!v1 || !v2) return alert('Seleziona data/ora inizio e fine.');

            var datePart  = v1.split(' ')[0];
            var startTime = v1.split(' ')[1];
            var endTime   = v2.split(' ')[1];
            if (!datePart || !startTime || !endTime) return alert('Formato non valido. Seleziona data + ora.');

            loadedData.arrivalTimeRestrictions = loadedData.arrivalTimeRestrictions || {};
            loadedData.arrivalTimeRestrictions[datePart] = loadedData.arrivalTimeRestrictions[datePart] || [];
            loadedData.arrivalTimeRestrictions[datePart].push({ start: startTime, end: endTime });

            // Flatten for display
            var arr = [];
            for (var d in loadedData.arrivalTimeRestrictions) {
                if (!loadedData.arrivalTimeRestrictions.hasOwnProperty(d)) continue;
                loadedData.arrivalTimeRestrictions[d].forEach(function (r) {
                    arr.push(d + ' ' + r.start + ' → ' + r.end);
                });
            }
            renderList('displayArrivalRestrictions', arr, 'arrivalRestrictions');
            document.getElementById('arrivalRestrictions').value  = '';
            document.getElementById('arrivalRestrictions2').value = '';
            break;
        }

        case 'lengthRestrictions': {
            var startDate = document.getElementById('lengthRestrictionsStart').value.trim();
            var endDate   = document.getElementById('lengthRestrictionsEnd').value.trim();
            var lengths   = getSelectedLengths();
            var timeStart = document.getElementById('lengthTimeStart').value.trim();
            var timeEnd   = document.getElementById('lengthTimeEnd').value.trim();

            if (!startDate || !endDate) return alert('Seleziona data inizio e fine.');
            if (lengths.length === 0)   return alert('Seleziona almeno una lunghezza.');
            // If one time is set, both must be
            if ((timeStart && !timeEnd) || (!timeStart && timeEnd))
                return alert('Seleziona sia ora inizio che ora fine, oppure nessuna.');
            // Hours belong to a single day (the clock is hidden otherwise; this also covers dates changed after choosing hours).
            if (timeStart && startDate !== endDate)
                return alert('La fascia oraria è ammessa solo se data inizio e data fine coincidono.');

            loadedData.lengthRestrictions = loadedData.lengthRestrictions || [];
            lengths.forEach(function (len) {
                var entry = {
                    startDate: startDate,
                    endDate:   endDate,
                    length:    len
                };
                if (timeStart && timeEnd) {
                    entry.startTime = timeStart;
                    entry.endTime   = timeEnd;
                }
                loadedData.lengthRestrictions.push(entry);
            });

            renderList('displayLengthRestrictions',
                loadedData.lengthRestrictions.map(formatLengthEntry),
                'lengthRestrictions');

            // Reset inputs
            document.getElementById('lengthRestrictionsStart').value = '';
            document.getElementById('lengthRestrictionsEnd').value   = '';
            document.getElementById('lengthTimeStart').value = '';
            document.getElementById('lengthTimeEnd').value   = '';
            syncLengthTimeToggle();
            clearSelectedLengths();
            break;
        }
    }
}

// ============================================================
//  Remove entries (delegated click on .remove-entry)
// ============================================================
function bindRemoveEntries() {
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.remove-entry');
        if (!btn) return;
        e.stopPropagation();
        e.preventDefault();

        var field = btn.getAttribute('data-field');
        var index = parseInt(btn.getAttribute('data-index'), 10);

        switch (field) {
            case 'disabledArrival':
                loadedData.arrivalDisabledDates.splice(index, 1);
                renderList('displayDisabledArrival', loadedData.arrivalDisabledDates, field);
                break;

            case 'disabledDeparture':
                loadedData.departureDisabledDates.splice(index, 1);
                renderList('displayDisabledDeparture', loadedData.departureDisabledDates, field);
                break;

            case 'receptionHours':
                loadedData.globalAvailability = null;
                clearDisplay('displayReceptionHours');
                break;

            case 'arrivalRestrictions': {
                // Flatten, identify removed entry, reconstruct
                var flat = [];
                for (var d in loadedData.arrivalTimeRestrictions) {
                    if (!loadedData.arrivalTimeRestrictions.hasOwnProperty(d)) continue;
                    loadedData.arrivalTimeRestrictions[d].forEach(function (r) {
                        flat.push({ date: d, start: r.start, end: r.end });
                    });
                }
                var removed = flat[index];
                if (removed) {
                    var dateRanges = loadedData.arrivalTimeRestrictions[removed.date];
                    loadedData.arrivalTimeRestrictions[removed.date] =
                        dateRanges.filter(function (r) {
                            return r.start !== removed.start || r.end !== removed.end;
                        });
                    if (loadedData.arrivalTimeRestrictions[removed.date].length === 0) {
                        delete loadedData.arrivalTimeRestrictions[removed.date];
                    }
                }
                // Re-render
                var arr = [];
                for (var dd in loadedData.arrivalTimeRestrictions) {
                    if (!loadedData.arrivalTimeRestrictions.hasOwnProperty(dd)) continue;
                    loadedData.arrivalTimeRestrictions[dd].forEach(function (r) {
                        arr.push(dd + ' ' + r.start + ' → ' + r.end);
                    });
                }
                renderList('displayArrivalRestrictions', arr, field);
                break;
            }

            case 'autoBlock':
                dismissAutoBlock(autoItems[index]);
                break;

            case 'lengthRestrictions':
                loadedData.lengthRestrictions.splice(index, 1);
                renderList(
                    'displayLengthRestrictions',
                    loadedData.lengthRestrictions.map(formatLengthEntry),
                    field
                );
                break;
        }
    });
}

// ============================================================
//  Form submit → POST to bUI.php
// ============================================================
function bindFormSubmit() {
    document.getElementById('resForm').addEventListener('submit', function (e) {
        e.preventDefault();

        fetch('bUI.php', {
            method: 'POST',
            headers: {
                'Content-Type':  'application/json',
                'X-CSRF-Token':  CSRF_TOKEN
            },
            body: JSON.stringify(loadedData)
        })
        .then(function (res) { return res.json(); })
        .then(function (result) {
            alert(result.message || result.error || 'Risultato sconosciuto.');
        })
        .catch(function (err) {
            alert('Errore di rete: ' + err.message);
        });
    });
}

// ============================================================
//  Length restrictions — optional time toggle
// ============================================================

/**
 * The clock button (hours for a length rule) is shown only when start date and end date are both chosen AND equal:
 * the public form shows a visitor "the hours allowed for that length on that date", which has no meaning for a range.
 * When the dates differ (or one is empty) the button and the two time fields are hidden and any chosen hours are cleared,
 * so a range can never be saved with hours. Without hours the rule blocks the whole day(s), as always.
 */
function syncLengthTimeToggle() {
    var btn      = document.getElementById('lengthTimeToggle');
    var startEl  = document.getElementById('lengthTimeStart');
    var endEl    = document.getElementById('lengthTimeEnd');
    if (!btn || !startEl || !endEl) return;

    var startDate = document.getElementById('lengthRestrictionsStart').value.trim();
    var endDate   = document.getElementById('lengthRestrictionsEnd').value.trim();
    var sameDay   = startDate !== '' && startDate === endDate;

    btn.hidden = !sameDay;
    if (!sameDay) {
        startEl.hidden = true;
        endEl.hidden   = true;
        startEl.value  = '';
        endEl.value    = '';
        btn.classList.remove('active');
    }
}

function bindLengthTimeToggle() {
    var btn = document.getElementById('lengthTimeToggle');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var startEl = document.getElementById('lengthTimeStart');
        var endEl   = document.getElementById('lengthTimeEnd');
        var showing = !startEl.hidden;
        startEl.hidden = showing;
        endEl.hidden   = showing;
        btn.classList.toggle('active', !showing);
        if (showing) {
            // Clear values when hiding
            startEl.value = '';
            endEl.value   = '';
        }
    });
}

// ============================================================
//  Custom multi-select dropdown
// ============================================================
var dropdownSelectedValues = [];

function initDropdown() {
    var dropdown = document.getElementById('lengthDropdown');
    var selected = document.getElementById('dropdownSelected');
    var options  = document.getElementById('dropdownOptions');
    if (!dropdown || !selected || !options) return;

    var items = options.querySelectorAll('div');

    // Toggle options visibility
    selected.addEventListener('click', function (e) {
        e.stopPropagation();
        options.classList.toggle('show');
    });

    // Toggle individual option selection
    items.forEach(function (item) {
        item.addEventListener('click', function (e) {
            e.stopPropagation();
            var value = item.getAttribute('data-value');

            var idx = dropdownSelectedValues.indexOf(value);
            if (idx !== -1) {
                dropdownSelectedValues.splice(idx, 1);
                item.classList.remove('selected');
            } else {
                dropdownSelectedValues.push(value);
                item.classList.add('selected');
            }

            selected.textContent = dropdownSelectedValues.length
                ? dropdownSelectedValues.join(', ') + ' ▾'
                : 'Seleziona lunghezza ▾';
        });
    });

    // Close when clicking outside
    document.addEventListener('click', function (e) {
        if (!dropdown.contains(e.target)) {
            options.classList.remove('show');
        }
    });
}

function getSelectedLengths() {
    return dropdownSelectedValues.slice();
}

function clearSelectedLengths() {
    dropdownSelectedValues = [];
    var options = document.getElementById('dropdownOptions');
    if (options) {
        options.querySelectorAll('div').forEach(function (el) {
            el.classList.remove('selected');
        });
    }
    var sel = document.getElementById('dropdownSelected');
    if (sel) sel.textContent = 'Seleziona lunghezza ▾';
}

// ============================================================
//  Utilities
// ============================================================
function pad(n) {
    return n.toString().padStart(2, '0');
}