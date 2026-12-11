'use strict';



// ============================================================

//  registra.js —

//  Version : 4.1

//

//  Companion to registra.php (standalone new registration).

//  Billing logic is identical to edit.js / fai_entrare.js.

//

//  CSP compliance:

//    • element.style.display → el.hidden = true/false

//    • onclick= → addEventListener

//    • oninput= / onkeydown= → addEventListener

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



    var amountInput  = document.getElementById('amount');

    var advanceInput = document.getElementById('amountAdvance');



    // ── Initial state — both amount inputs disabled ──────

    amountInput.value    = '';

    amountInput.disabled = true;



    advanceInput.value    = '';

    advanceInput.disabled = true;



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



    // Form submit — validate readonly date fields, then recalculate before POST

    document.getElementById('registraForm').addEventListener('submit', function (e) {

        if (!validateDateTimeFields()) {

            e.preventDefault();

            return;

        }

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



    // Uppercase auto-conversion for Name and Plate

    document.getElementById('name').addEventListener('input', function () {

        this.value = this.value.toUpperCase();

    });



    document.getElementById('plate').addEventListener('input', function () {

        this.value = this.value.toUpperCase();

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

    calculateAndDisplayCharge();

}



// ============================================================

//  Validation — arrival/departure are readonly, so the native

//  `required` attribute never blocks submission for them.

// ============================================================

function validateDateTimeFields() {

    var arrival   = document.getElementById('arrivalDateTime').value.trim();

    var departure = document.getElementById('departureDateTime').value.trim();

    var missing   = [];



    if (!arrival)   missing.push('Data/Ora di arrivo');

    if (!departure) missing.push('Data/Ora di partenza');



    if (missing.length > 0) {

        showFormError('Campi obbligatori mancanti: ' + missing.join(', ') + '.');

        return false;

    }



    clearFormError();

    return true;

}



function showFormError(message) {

    var errorEl = document.getElementById('formErrorMsg');

    if (!errorEl) {

        errorEl           = document.createElement('p');

        errorEl.id        = 'formErrorMsg';

        errorEl.className = 'error-msg';

        var form = document.getElementById('registraForm');

        form.parentNode.insertBefore(errorEl, form);

    }

    errorEl.textContent = message;

}



function clearFormError() {

    var errorEl = document.getElementById('formErrorMsg');

    if (errorEl) errorEl.remove();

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

//  Billing — identical logic to edit.js / fai_entrare.js

// ============================================================

function calculateAndDisplayCharge() {

    var arrivalInput   = document.getElementById('arrivalDateTime').value;

    var departureInput = document.getElementById('departureDateTime').value;

    var hasCar         = document.getElementById('hasCar').checked;

    var selectedAmpers = parseFloat(document.getElementById('corrente').value);



    // New registration — not saved yet, so its Timestamp will be
    // today's date (registra.php INSERT: `Timestamp` = CURDATE()).
    // From 20/11/2026 on this always returns the flat 20 model.
    var model = window.Billing.getTariffModel(new Date());

    window.Billing.updateCorrenteLabels(document.getElementById('corrente'), model);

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

            totalCharge    += window.Billing.calculateDailyRate(totalHours - hoursRemaining, model);

            hoursRemaining -= 24;

            ampersCharge   += model.AMPERS_DAILY
                ? window.Billing.calculateAmpersDaily(selectedAmpers, model)
                : calculateAmpersCharge(selectedAmpers);

            if (hasCar) carCharge += 5;

        } else {

            totalCharge  += window.Billing.calculateAdditionalHoursRate(totalHours - hoursRemaining, hoursRemaining, model);

            ampersCharge += model.AMPERS_DAILY
                ? window.Billing.calculateAmpersExtra(hoursRemaining, selectedAmpers, model)
                : calculateAmpersCharge(selectedAmpers);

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