'use strict';

// ============================================================
//  prenota.js —  |  New Booking Form
//
//  CSP compliance (style-src 'self' + script-src 'self'):
//    • No inline onclick / oninput / onkeydown / onchange.
//    • No element.style writes.
//    • Date picker show/hide: el.hidden = true/false  (DOM
//      attribute, not a style write).
//    • amountSection show/hide: same el.hidden pattern.
//
//  Date-picker and billing logic are identical to edit.js.
//  Registration code is generated server-side; no localStorage.
// ============================================================

let currentDate  = new Date();
let selectedDate = new Date();
let activeField  = '';

document.addEventListener('DOMContentLoaded', function () {

    // New record: its Timestamp will be today, so use today's tariff model
    // for the dropdown labels (server default = new prices).
    window.Billing.updateCorrenteLabels(
        document.getElementById('corrente'),
        window.Billing.getTariffModel(new Date())
    );

    // Seed the calendar and time picker immediately so they are
    // ready when the user first clicks a date field.
    populateCalendar(currentDate);
    populateTimePicker();

    setupEventListeners();

});

// ============================================================
//  Event listener wiring — zero inline handlers in HTML
// ============================================================
function setupEventListeners() {

    // ── Date fields open the picker ────────────────────────
    document.getElementById('arrivalDateTime').addEventListener('click', function () {
        showDatePicker('arrival');
    });

    document.getElementById('departureDateTime').addEventListener('click', function () {
        showDatePicker('departure');
    });

    // ── Done button closes the picker ──────────────────────
    document.getElementById('closeDatePicker').addEventListener('click', function () {
        updateInputField();
        hideDatePicker();
    });

    // ── Month navigation ───────────────────────────────────
    document.querySelectorAll('button[data-month-change]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            changeMonth(parseInt(btn.dataset.monthChange, 10));
        });
    });

    // ── Paid checkbox ──────────────────────────────────────
    document.getElementById('paid').addEventListener('change', function () {
        toggleAmountInput();
        calculateAndDisplayCharge();
    });

    // ── Has Car / Corrente recalculate on change ───────────
    document.getElementById('hasCar').addEventListener('change', calculateAndDisplayCharge);
    document.getElementById('corrente').addEventListener('change', calculateAndDisplayCharge);

    // ── Uppercase: name, plate, nationality ────────────────
    ['name', 'plate', 'nationality'].forEach(function (id) {
        var el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('input', function () {
            var pos = el.selectionStart;
            el.value = el.value.toUpperCase();
            el.setSelectionRange(pos, pos);
        });
    });

    // ── Notes textarea — block Enter (newlines corrupt data)
    document.getElementById('notes').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
    });

    // ── Form submit — ensure totalCharge is up-to-date ────
    // arrivalDateTime is readonly, so the browser's native
    // `required` validation never runs on it (readonly fields
    // are barred from constraint validation). Without this
    // check, a missing arrival date slips past the browser
    // straight to the server, which redirects back to a blank
    // GET request — silently wiping every field the user had
    // already filled in. Catch it client-side instead.
    document.getElementById('prenota-form').addEventListener('submit', function (e) {
        calculateAndDisplayCharge();

        if (!document.getElementById('arrivalDateTime').value) {
            e.preventDefault();
            alert('Selezionare una data di arrivo.');
            document.getElementById('arrivalDateTime').focus();
        }
    });

}

// ============================================================
//  Date picker — show / hide
// ============================================================
function showDatePicker(field) {
    activeField = field + 'DateTime';
    var existingValue = document.getElementById(activeField).value;

    if (existingValue) {
        selectedDate = parseDateFromInput(existingValue);
        currentDate  = new Date(selectedDate);
    } else {
        selectedDate = new Date();
        currentDate  = new Date();
    }

    document.getElementById('datePicker').hidden         = false;
    document.getElementById('datePickerBackdrop').hidden = false;

    populateCalendar(currentDate);
    populateTimePicker();
    highlightSelectedTime();
}

function hideDatePicker() {
    document.getElementById('datePicker').hidden         = true;
    document.getElementById('datePickerBackdrop').hidden = true;
}

// ============================================================
//  Calendar
// ============================================================
function changeMonth(change) {
    currentDate.setDate(1);
    currentDate.setMonth(currentDate.getMonth() + change);
    populateCalendar(currentDate);
}

function populateCalendar(date) {
    var calendarBody = document.getElementById('calendarBody');
    calendarBody.innerHTML = '';

    document.getElementById('currentMonthYear').textContent =
        date.toLocaleString('default', { month: 'long' }) + ' ' + date.getFullYear();

    var firstDayOfMonth = new Date(date.getFullYear(), date.getMonth(), 1).getDay();
    var daysInMonth     = new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate();
    var dateCellIndex   = 1;

    for (var row = 0; row < 6; row++) {
        var tr = calendarBody.insertRow();
        for (var col = 0; col < 7; col++) {
            var td = tr.insertCell();
            if ((row === 0 && col < firstDayOfMonth) || dateCellIndex > daysInMonth) {
                td.innerHTML = '';
            } else {
                td.innerHTML = dateCellIndex;
                if (
                    selectedDate.getDate()     === dateCellIndex &&
                    selectedDate.getMonth()    === date.getMonth() &&
                    selectedDate.getFullYear() === date.getFullYear()
                ) {
                    td.classList.add('selected');
                } else {
                    td.classList.remove('selected');
                }
                td.addEventListener('click', (function (d) {
                    return function () { selectCalendarDate(d); };
                })(dateCellIndex));
                dateCellIndex++;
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
    if (isNaN(newDate.getTime())) {
        console.error('Invalid date selected:', day, selectedDate);
        return;
    }
    selectedDate = newDate;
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

    for (var i = 8; i < 21; i++) {
        var hourDiv       = document.createElement('div');
        hourDiv.textContent = i.toString().padStart(2, '0');
        hourDiv.className   = 'time-item' + (selectedDate.getHours() === i ? ' selected' : '');
        hourDiv.addEventListener('click', (function (v) {
            return function () { selectTime(v, true); };
        })(i));
        hourPicker.appendChild(hourDiv);
    }

    for (var j = 0; j < 60; j += 5) {
        var minuteDiv       = document.createElement('div');
        minuteDiv.textContent = j.toString().padStart(2, '0');
        minuteDiv.className   = 'time-item' + (selectedDate.getMinutes() === j ? ' selected' : '');
        minuteDiv.addEventListener('click', (function (v) {
            return function () { selectTime(v, false); };
        })(j));
        minutePicker.appendChild(minuteDiv);
    }
}

function selectTime(value, isHour) {
    var hours   = selectedDate.getHours();
    var minutes = selectedDate.getMinutes();
    if (isHour) {
        hours   = value;
    } else {
        minutes = value;
    }
    selectedDate = new Date(
        selectedDate.getFullYear(),
        selectedDate.getMonth(),
        selectedDate.getDate(),
        hours,
        minutes
    );
    highlightSelectedTime();
    updateInputField();
}

function highlightSelectedTime() {
    document.querySelectorAll('#hourPicker .time-item').forEach(function (div) {
        var hourValue = parseInt(div.textContent, 10);
        div.classList.toggle('selected', hourValue === selectedDate.getHours());
    });
    document.querySelectorAll('#minutePicker .time-item').forEach(function (div) {
        var minuteValue = parseInt(div.textContent, 10);
        div.classList.toggle('selected', minuteValue === selectedDate.getMinutes());
    });
}

// ============================================================
//  Input field — write formatted date string
// ============================================================
function parseDateFromInput(inputValue) {
    var parts = inputValue.match(/(\d{2})\/(\d{2})\/(\d{4}) (\d{2}):(\d{2})/);
    if (parts) {
        var mapped = parts.map(function (p) { return parseInt(p, 10); });
        return new Date(mapped[3], mapped[2] - 1, mapped[1], mapped[4], mapped[5]);
    }
    console.error('Failed to parse date from input:', inputValue);
    return new Date();
}

function updateInputField() {
    if (!selectedDate || isNaN(selectedDate.getTime())) {
        console.error('Attempting to update input with invalid date:', selectedDate);
        return;
    }
    var day    = selectedDate.getDate().toString().padStart(2, '0');
    var month  = (selectedDate.getMonth() + 1).toString().padStart(2, '0');
    var year   = selectedDate.getFullYear();
    var hours  = selectedDate.getHours().toString().padStart(2, '0');
    var mins   = selectedDate.getMinutes().toString().padStart(2, '0');

    document.getElementById(activeField).value = day + '/' + month + '/' + year + ' ' + hours + ':' + mins;
    calculateAndDisplayCharge();
}

// ============================================================
//  Amount section toggle
// ============================================================
function toggleAmountInput() {
    var checkbox  = document.getElementById('paid');
    var container = document.getElementById('amountSection');
    var input     = document.getElementById('amount');

    if (checkbox.checked) {
        container.hidden = false;
        input.disabled   = false;
    } else {
        container.hidden = true;
        input.value      = '';
        input.disabled   = true;
    }
}

// ============================================================
//  Wall-clock hours (compensates for DST / ora legale shifts)
// ============================================================
function getWallClockHours(start, end) {
    var elapsed  = (end - start) / (1000 * 60 * 60);
    var dstShift = (start.getTimezoneOffset() - end.getTimezoneOffset()) / 60;
    return elapsed + dstShift;
}

// ============================================================
//  Billing — identical logic to edit.js / interfaccia.js
// ============================================================
function calculateAndDisplayCharge() {
    var arrivalInput   = document.getElementById('arrivalDateTime').value;
    var departureInput = document.getElementById('departureDateTime').value;
    var hasCar         = document.getElementById('hasCar').checked;
    var selectedAmpers = parseFloat(document.getElementById('corrente').value);

    // New booking — not saved yet, so its Timestamp will be today's
    // date (prenota.php INSERT: `Timestamp` = CURDATE()).
    // From 20/11/2026 on this always returns the flat 20 model.
    var model = window.Billing.getTariffModel(new Date());

    window.Billing.updateCorrenteLabels(document.getElementById('corrente'), model);

    if (!arrivalInput || !departureInput) return;

    var arrivalDate   = parseDateFromInput(arrivalInput);
    var departureDate = parseDateFromInput(departureInput);
    var totalHours    = Math.ceil(getWallClockHours(arrivalDate, departureDate));

    var totalCharge    = 0;
    var hoursRemaining = totalHours;
    var carCharge      = 0;
    var ampersCharge   = 0;

    while (hoursRemaining > 0) {
        if (hoursRemaining >= 24) {
            totalCharge    += window.Billing.calculateDailyRate(totalHours - hoursRemaining, model);
            ampersCharge   += model.AMPERS_DAILY
                ? window.Billing.calculateAmpersDaily(selectedAmpers, model)
                : calculateAmpersCharge(selectedAmpers);
            if (hasCar) carCharge += 5;
            hoursRemaining -= 24;
        } else {
            totalCharge  += window.Billing.calculateAdditionalHoursRate(totalHours - hoursRemaining, hoursRemaining, model);
            ampersCharge += model.AMPERS_DAILY
                ? window.Billing.calculateAmpersExtra(hoursRemaining, selectedAmpers, model)
                : Math.min(hoursRemaining * 2, calculateAmpersCharge(selectedAmpers));
            if (hasCar) carCharge += Math.min(5, hoursRemaining);
            break;
        }
    }

    totalCharge += carCharge + ampersCharge;
    document.getElementById('totalCharge').value = totalCharge.toFixed(2);
}

// Historical electricity prices — used only for records billed
// under the legacy / flat 18 models (Timestamp before 20/11/2026).
function calculateAmpersCharge(corrente) {
    switch (corrente) {
        case 4:   return 0;
        case 7:   return 6;
        case 10:  return 10;
        default:  return 0;
    }
}