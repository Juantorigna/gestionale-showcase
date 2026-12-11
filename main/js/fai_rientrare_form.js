'use strict';

// ============================================================
//  fai_rientrare_form.js —
//
//  Logic is identical to fai_entrare.js.
//  The only difference is the form element ID:
//    faiEntrareForm  →  faiRientrareForm
//
//  CSP-compliance (same rules as fai_entrare.js):
//    • element.style.display  → el.hidden = true/false  (DOM attribute)
//    • onclick= in HTML       → addEventListener
//    • hourDiv.onclick = ...  → addEventListener + IIFE closure
// ============================================================

let currentDate  = new Date();
let selectedDate = new Date();
let activeField  = '';

document.addEventListener('DOMContentLoaded', function () {

    // Re-entry: registrati follows today's model, stanziali keeps the old
    // prices (model null). Labels only, the total is not recalculated.
    window.Billing.updateCorrenteLabels(
        document.getElementById('corrente'),
        document.getElementById('destination').value === 'registrati'
            ? window.Billing.getTariffModel(new Date())
            : null
    );

    const paidCheckbox    = document.getElementById('paid');
    const amountInput     = document.getElementById('amount');
    const advanceCheckbox = document.getElementById('paidInAdvance');
    const advanceInput    = document.getElementById('amountAdvance');

    // ── Paid checkbox — initial state ─────────────────────
    if (!paidCheckbox.checked) {
        amountInput.value    = '';
        amountInput.disabled = true;
    }

    // ── PaidInAdvance — initial state ──────────────────────
    if (!advanceCheckbox.checked) {
        advanceInput.value    = '';
        advanceInput.disabled = true;
    } else {
        advanceInput.disabled = false;
    }

    setupEventListeners();

    // Seed the calendar and time picker on page load
    populateCalendar(currentDate);
    populateTimePicker();

});

// ============================================================
//  Event listener wiring
// ============================================================
function setupEventListeners() {

    // Date inputs open picker
    document.getElementById('arrivalDateTime').addEventListener('click', function () {
        showDatePicker('arrival');
    });

    document.getElementById('departureDateTime').addEventListener('click', function () {
        showDatePicker('departure');
    });

    // Form submit — recalculate before POST
    document.getElementById('faiRientrareForm').addEventListener('submit', function () {
        calculateAndDisplayCharge();
    });

    // Done button
    document.getElementById('closeDatePicker').addEventListener('click', function () {
        updateInputField();
        hideDatePicker();
    });

    // Month navigation buttons
    document.querySelectorAll('button[data-month-change]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            changeMonth(parseInt(btn.dataset.monthChange, 10));
        });
    });

    // Paid checkbox
    document.getElementById('paid').addEventListener('change', function () {
        toggleAmountInput();
        calculateAndDisplayCharge();
    });

    // Has Car
    document.getElementById('hasCar').addEventListener('change', calculateAndDisplayCharge);

    // Corrente
    document.getElementById('corrente').addEventListener('change', calculateAndDisplayCharge);

    // Paid in advance
    document.getElementById('paidInAdvance').addEventListener('change', toggleAdvanceAmountInput);

    // Notes textarea — block Enter key
    document.getElementById('notes').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
    });

}

// ============================================================
//  Date picker — show / hide
// ============================================================
function showDatePicker(field) {
    activeField = field + 'DateTime';
    const existingValue = document.getElementById(activeField).value;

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
    const calendarBody     = document.getElementById('calendarBody');
    calendarBody.innerHTML = '';

    const currentMonthYear = document.getElementById('currentMonthYear');
    currentMonthYear.textContent =
        date.toLocaleString('default', { month: 'long' }) + ' ' + date.getFullYear();

    const firstDayOfMonth = new Date(date.getFullYear(), date.getMonth(), 1).getDay();
    const daysInMonth     = new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate();

    let dateCellIndex = 1;

    for (let row = 0; row < 6; row++) {
        const tr = calendarBody.insertRow();
        for (let col = 0; col < 7; col++) {
            const td = tr.insertCell();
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
    const newDate = new Date(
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
    const hourPicker   = document.getElementById('hourPicker');
    const minutePicker = document.getElementById('minutePicker');

    hourPicker.innerHTML   = '';
    minutePicker.innerHTML = '';

    for (let i = 8; i < 21; i++) {
        const hourDiv       = document.createElement('div');
        hourDiv.textContent = i.toString().padStart(2, '0');
        hourDiv.className   = 'time-item' + (selectedDate.getHours() === i ? ' selected' : '');
        hourDiv.addEventListener('click', (function (v) {
            return function () { selectTime(v, true); };
        })(i));
        hourPicker.appendChild(hourDiv);
    }

    for (let i = 0; i < 60; i += 5) {
        const minuteDiv       = document.createElement('div');
        minuteDiv.textContent = i.toString().padStart(2, '0');
        minuteDiv.className   = 'time-item' + (selectedDate.getMinutes() === i ? ' selected' : '');
        minuteDiv.addEventListener('click', (function (v) {
            return function () { selectTime(v, false); };
        })(i));
        minutePicker.appendChild(minuteDiv);
    }
}

function selectTime(value, isHour) {
    let hours   = selectedDate.getHours();
    let minutes = selectedDate.getMinutes();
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
        if (hourValue === selectedDate.getHours()) {
            div.classList.add('selected');
        } else {
            div.classList.remove('selected');
        }
    });
    document.querySelectorAll('#minutePicker .time-item').forEach(function (div) {
        var minuteValue = parseInt(div.textContent, 10);
        if (minuteValue === selectedDate.getMinutes()) {
            div.classList.add('selected');
        } else {
            div.classList.remove('selected');
        }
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
    } else {
        console.error('Failed to parse date from input:', inputValue);
        return new Date();
    }
}

function updateInputField() {
    if (!selectedDate || isNaN(selectedDate.getTime())) {
        console.error('Attempting to update input with invalid date:', selectedDate);
        return;
    }
    var day     = selectedDate.getDate().toString().padStart(2, '0');
    var month   = (selectedDate.getMonth() + 1).toString().padStart(2, '0');
    var year    = selectedDate.getFullYear();
    var hours   = selectedDate.getHours().toString().padStart(2, '0');
    var minutes = selectedDate.getMinutes().toString().padStart(2, '0');
    var formattedDateTime = day + '/' + month + '/' + year + ' ' + hours + ':' + minutes;

    document.getElementById(activeField).value = formattedDateTime;
    calculateAndDisplayCharge();
}

// ============================================================
//  Amount section toggles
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

function toggleAdvanceAmountInput() {
    var checkbox  = document.getElementById('paidInAdvance');
    var container = document.getElementById('amountAdvanceSection');
    var input     = document.getElementById('amountAdvance');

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
//  Billing — identical logic to fai_entrare.js / edit.js
// ============================================================
function calculateAndDisplayCharge() {
    var arrivalInput   = document.getElementById('arrivalDateTime').value;
    var departureInput = document.getElementById('departureDateTime').value;
    var hasCar         = document.getElementById('hasCar').checked;
    var selectedAmpers = parseFloat(document.getElementById('corrente').value);

    // Stanziali always bills under the old (legacy) formula, with no
    // cutoff switch (model = null). Only a re-entry into registrati is
    // a Timestamp = CURDATE() row, billed with today's model — flat 20
    // from 20/11/2026 on.
    var destination = document.getElementById('destination').value;
    var model        = destination === 'registrati'
        ? window.Billing.getTariffModel(new Date())
        : null;

    // Dropdown prices follow the destination (restored for stanziali)
    window.Billing.updateCorrenteLabels(document.getElementById('corrente'), model);

    // true only for models that bring their own electricity prices
    var newAmpers = !!(model && model.AMPERS_DAILY);

    if (!arrivalInput || !departureInput) return;

    var arrivalDate    = parseDateFromInput(arrivalInput);
    var departureDate  = parseDateFromInput(departureInput);
    var totalHours     = Math.ceil(getWallClockHours(arrivalDate, departureDate));

    var totalCharge    = 0;
    var hoursRemaining = totalHours;
    var carCharge      = 0;
    var ampersCharge   = 0;

    while (hoursRemaining > 0) {
        if (hoursRemaining >= 24) {
            totalCharge    += model
                ? window.Billing.calculateDailyRate(totalHours - hoursRemaining, model)
                : calculateLegacyDailyRate(totalHours - hoursRemaining);
            hoursRemaining -= 24;
            ampersCharge   += newAmpers
                ? window.Billing.calculateAmpersDaily(selectedAmpers, model)
                : calculateAmpersCharge(selectedAmpers);
            if (hasCar) carCharge += 5;
        } else {
            totalCharge  += model
                ? window.Billing.calculateAdditionalHoursRate(totalHours - hoursRemaining, hoursRemaining, model)
                : calculateLegacyAdditionalHoursRate(totalHours - hoursRemaining, hoursRemaining);
            ampersCharge += newAmpers
                ? window.Billing.calculateAmpersExtra(hoursRemaining, selectedAmpers, model)
                : calculateAmpersCharge(selectedAmpers);
            if (hasCar) carCharge += Math.min(5, hoursRemaining);
            break;
        }
    }

    totalCharge += carCharge + ampersCharge;
    document.getElementById('totalCharge').value = totalCharge.toFixed(2);
}

// Stanziali destination — always legacy, no cutoff, mirrors stanziali.js
function calculateLegacyDailyRate(hoursElapsed) {
    var cycleDay = Math.floor(hoursElapsed / 24) % 9;
    return cycleDay < 3 ? 18 : 15;
}

function calculateLegacyAdditionalHoursRate(hoursElapsed, additionalHours) {
    var cycleDay               = Math.floor(hoursElapsed / 24) % 9;
    var ratePerHour            = 3;
    var maxHoursBeforeFullRate = (cycleDay < 3) ? 6 : 5;
    var fullDayRate            = (cycleDay < 3) ? 18 : 15;

    if (additionalHours <= maxHoursBeforeFullRate) {
        return additionalHours * ratePerHour;
    } else {
        return fullDayRate;
    }
}

// Historical electricity prices — stanziali destination, and
// registrati only under the legacy / flat 18 models.
function calculateAmpersCharge(corrente) {
    switch (corrente) {
        case 4:   return 0
        case 7:   return 6;
        case 10:  return 10;
        default:  return 0;
    }
}