'use strict';

// ============================================================
//  registra_stanziali.js —
//  Version : 4.1
//
//  Companion to registra_stanziali.php (stanziali table).
//  Billing logic identical to edit_stanziali.js.
//  Differences vs registra.js (registrati):
//    • Form ID: registraStanzialiForm
//    • No Chiavetta field (not in stanziali schema)
//    • Full corrente range 4–16 with per-value ampersCharge
//
//  CSP compliance:
//    • element.style.display → el.hidden = true/false
//    • onclick= → addEventListener
//    • onkeydown= → addEventListener
// ============================================================

var currentDate  = new Date();
var selectedDate = new Date();
var activeField  = '';

document.addEventListener('DOMContentLoaded', function () {

    var paidCheckbox    = document.getElementById('paid');
    var amountInput     = document.getElementById('amount');
    var advanceCheckbox = document.getElementById('paidInAdvance');
    var advanceInput    = document.getElementById('amountAdvance');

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

    // ── Uppercase enforcement ──────────────────────────────
    var nameInput  = document.getElementById('name');
    var plateInput = document.getElementById('plate');
    nameInput.addEventListener('input', function () {
        nameInput.value = nameInput.value.toUpperCase();
    });
    plateInput.addEventListener('input', function () {
        plateInput.value = plateInput.value.toUpperCase();
    });

    // ── Notes: block Enter key ─────────────────────────────
    var notesField = document.getElementById('notes');
    notesField.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
    });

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
    document.getElementById('registraStanzialiForm').addEventListener('submit', function () {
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

    // Paid checkbox toggle
    document.getElementById('paid').addEventListener('change', toggleAmountInput);

    // PaidInAdvance checkbox toggle
    document.getElementById('paidInAdvance').addEventListener('change', toggleAdvanceAmountInput);

    // Has-car and corrente trigger recalculation
    document.getElementById('hasCar').addEventListener('change', calculateAndDisplayCharge);
    document.getElementById('corrente').addEventListener('change', calculateAndDisplayCharge);
}

// ============================================================
//  Calendar
// ============================================================
function populateCalendar(date) {
    var calendarBody = document.getElementById('calendarBody');
    calendarBody.innerHTML = '';
    var currentMonthYear = document.getElementById('currentMonthYear');
    currentMonthYear.textContent =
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
                    selectedDate.getDate()      === dateCellIndex &&
                    selectedDate.getMonth()     === date.getMonth() &&
                    selectedDate.getFullYear()  === date.getFullYear()
                ) {
                    td.classList.add('selected');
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
        currentDate.getFullYear(), currentDate.getMonth(), day,
        selectedDate.getHours(), selectedDate.getMinutes()
    );
    if (isNaN(newDate.getTime())) {
        console.error('Invalid date selected:', day, selectedDate);
        return;
    }
    selectedDate = newDate;
    populateCalendar(currentDate);
    updateInputField();
}

function changeMonth(change) {
    currentDate.setDate(1);
    currentDate.setMonth(currentDate.getMonth() + change);
    populateCalendar(currentDate);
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
        hourDiv.addEventListener('click', (function (h) {
            return function () { selectTime(h, true); };
        })(i));
        hourPicker.appendChild(hourDiv);
    }
    for (var j = 0; j < 60; j += 5) {
        var minuteDiv       = document.createElement('div');
        minuteDiv.textContent = j.toString().padStart(2, '0');
        minuteDiv.className   = 'time-item' + (selectedDate.getMinutes() === j ? ' selected' : '');
        minuteDiv.addEventListener('click', (function (m) {
            return function () { selectTime(m, false); };
        })(j));
        minutePicker.appendChild(minuteDiv);
    }
}

function selectTime(value, isHour) {
    var hours   = selectedDate.getHours();
    var minutes = selectedDate.getMinutes();
    if (isHour) { hours = value; } else { minutes = value; }
    selectedDate = new Date(
        selectedDate.getFullYear(), selectedDate.getMonth(), selectedDate.getDate(),
        hours, minutes
    );
    highlightSelectedTime();
    updateInputField();
}

function highlightSelectedTime() {
    var hourDivs = document.querySelectorAll('#hourPicker .time-item');
    hourDivs.forEach(function (div) {
        var hourValue = parseInt(div.textContent, 10);
        if (hourValue === selectedDate.getHours()) {
            div.classList.add('selected');
        } else {
            div.classList.remove('selected');
        }
    });
    var minuteDivs = document.querySelectorAll('#minutePicker .time-item');
    minuteDivs.forEach(function (div) {
        var minuteValue = parseInt(div.textContent, 10);
        if (minuteValue === selectedDate.getMinutes()) {
            div.classList.add('selected');
        } else {
            div.classList.remove('selected');
        }
    });
}

// ============================================================
//  Date picker show / hide (el.hidden — CSP safe)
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
    document.getElementById('datePickerBackdrop').hidden  = false;
    populateCalendar(currentDate);
    populateTimePicker();
    highlightSelectedTime();
}

function hideDatePicker() {
    document.getElementById('datePicker').hidden        = true;
    document.getElementById('datePickerBackdrop').hidden = true;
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
//  Amount section toggles (el.hidden — CSP safe)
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
//  Billing — identical logic to edit_stanziali.js
//  cycleDay = Math.floor(hoursElapsed / 24) % 9
// ============================================================
function calculateAndDisplayCharge() {
    var arrivalInput   = document.getElementById('arrivalDateTime').value;
    var departureInput = document.getElementById('departureDateTime').value;
    var hasCar         = document.getElementById('hasCar').checked;
    var selectedAmpers = parseFloat(document.getElementById('corrente').value);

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
            totalCharge    += calculateDailyRate(totalHours - hoursRemaining);
            hoursRemaining -= 24;
            ampersCharge   += calculateAmpersCharge(selectedAmpers);
            if (hasCar) carCharge += 5;
        } else {
            totalCharge  += calculateAdditionalHoursRate(totalHours - hoursRemaining, hoursRemaining);
            ampersCharge += calculateAmpersCharge(selectedAmpers);
            if (hasCar) carCharge += Math.min(5, hoursRemaining);
            break;
        }
    }

    totalCharge += carCharge + ampersCharge;
    document.getElementById('totalCharge').value = totalCharge.toFixed(2);
}

function calculateDailyRate(hoursElapsed) {
    var cycleDay = Math.floor(hoursElapsed / 24) % 9;
    return cycleDay < 3 ? 18 : 15;
}

function calculateAdditionalHoursRate(hoursElapsed, additionalHours) {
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

function calculateAmpersCharge(corrente) {
    switch (corrente) {
        case 4:   return 0;
        case 7:   return 6;
        case 10:  return 10;
        default:  return 0;
    }
}