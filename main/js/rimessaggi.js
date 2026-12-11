'use strict';

// ============================================================
//  rimessaggi.js —
//
//  Client-side logic for the new-rimessaggio form
//  (rimessaggi.php).  Logic mirrors fai_entrare.js with
//  rimessaggi-specific billing (9-day / 216-hour cycles).
//
//  CSP-compliance:
//    • element.style.display  → el.hidden = true/false
//    • onclick= in HTML       → addEventListener
//    • All handlers registered inside DOMContentLoaded
// ============================================================

let currentDate  = new Date();
let selectedDate = new Date();
let activeField  = '';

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

    // ── Uppercase inputs ──────────────────────────────────
    var nameField  = document.getElementById('name');
    var plateField = document.getElementById('plate');

    nameField.addEventListener('input', function () {
        this.value = this.value.toUpperCase();
    });
    plateField.addEventListener('input', function () {
        this.value = this.value.toUpperCase();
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
    document.getElementById('rimessaggiForm').addEventListener('submit', function () {
        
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
        
    });

1    // Notes textarea — block Enter key
    document.getElementById('notes').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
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
    currentDate.setMonth(currentDate.getMonth() + change);
    populateCalendar(currentDate);
}

function populateCalendar(date) {
    var calendarBody     = document.getElementById('calendarBody');
    calendarBody.innerHTML = '';

    var currentMonthYear = document.getElementById('currentMonthYear');
    currentMonthYear.textContent =
        date.toLocaleString('default', { month: 'long' }) + ' ' + date.getFullYear();

    var firstDayOfMonth = new Date(date.getFullYear(), date.getMonth(), 1).getDay();
    var daysInMonth     = new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate();

    var dateCellIndex = 1;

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
//  Billing — rimessaggi-specific 9-day cycle
//
//  Same cycle logic as fai_entrare.js / edit.js:
//    Days 1–3: €18/day,  Days 4–9: €15/day
//    Hourly rate: €3/hour capped at the daily rate
//    cycleDay = ((dayIndex) % 9) + 1
//
//  The 9-day cycle resets via modulo — this is critical.
// ============================================================