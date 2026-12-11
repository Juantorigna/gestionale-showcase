'use strict';
let _pendingDeleteForm = null;

// ============================================================
//  stanziali_interfaccia.js — Long-term residents dashboard
//  Version : 4.1
//
//  Column index map (0-based):
//    0  #
//    1  Categoria
//    2  Nazionalità
//    3  Nominativo       ← nameSearch
//    4  Targa            ← targaSearch
//    5  Arrivo           ← dateSearch / billing start
//    6  Uscita
//    7  Piazzola
//    8  Corrente         ← electric charge calc
//    9  Note / Auto      ← hasCar detection (.auto-btn)
//   10  Saldo            ← written by updateFinancials()
//   11  Da pagare        ← written by updateFinancials()
//   12  Già pagato       ← read by updateFinancials()
//   13  Totale           ← written by updateFinancials()
//   14  Fai uscire
//   15  Azioni
//
//  No inline handlers — all binding via addEventListener.
//  No element.style writes — visibility/highlighting via CSS classes.
// ============================================================

document.addEventListener('DOMContentLoaded', () => {

    bindNavButtons();
    bindSearchToggles();
    setupSearch('nameSearchInput',            3);  // col: Nominativo
    setupSearch('targaSearchInput',           4);  // col: Targa
    setupDateSearch('arrivalDateSearchInput', 5);  // col: Arrivo
    bindNotesModal();
    bindCheckoutForms();
    bindDeleteForms();
    updateFinancials();
    bindDeleteModal();

});

function bindDeleteModal() {
    const modal     = document.getElementById('deleteConfirmModal');
    const confirmEl = document.getElementById('deleteConfirmBtn');
    const cancelEl  = document.getElementById('deleteCancelBtn');
    if (!modal || !confirmEl || !cancelEl) return;
 
    // Confirm → submit the stored form reference
    confirmEl.addEventListener('click', () => {
        modal.classList.add('js-hidden');
        if (_pendingDeleteForm) {
            _pendingDeleteForm.submit();
            _pendingDeleteForm = null;
        }
    });
 
    // Cancel → close, discard reference
    cancelEl.addEventListener('click', () => {
        modal.classList.add('js-hidden');
        _pendingDeleteForm = null;
    });
 
    // Backdrop click → same as cancel
    modal.addEventListener('click', e => {
        if (e.target === modal) {
            modal.classList.add('js-hidden');
            _pendingDeleteForm = null;
        }
    });
}

// ============================================================
//  Navigation — [data-href] buttons
// ============================================================
function bindNavButtons() {
    document.querySelectorAll('button[data-href]').forEach(btn => {
        btn.addEventListener('click', () => {
            location.href = btn.dataset.href;
        });
    });
}

// ============================================================
//  Search toggles — [data-search-toggle] buttons
// ============================================================
function bindSearchToggles() {
    document.querySelectorAll('button[data-search-toggle]').forEach(btn => {
        btn.addEventListener('click', () => {
            const inputId  = btn.dataset.searchToggle;
            const el       = document.getElementById(inputId);
            if (!el) return;
            const isHidden = el.classList.contains('js-hidden');
            el.classList.toggle('js-hidden', !isHidden);
            if (isHidden) el.focus();
        });
    });
}

// Strip hyphens and spaces for plate matching
function normalise(str) {
    return str.toLowerCase().replace(/[\s\-]/g, '');
}

// Strip diacritics: Müller → muller, é → e
function stripDiacritics(str) {
    return str.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}

function setupSearch(inputId, colIndex) {
    const input = document.getElementById(inputId);
    if (!input) return;

    const isPlateSearch = colIndex === 4;

    input.addEventListener('keyup', () => {
        const term = isPlateSearch
            ? normalise(input.value)
            : stripDiacritics(input.value.toLowerCase());

        document.querySelectorAll('.client-table tbody tr').forEach(row => {
            const cell = row.cells[colIndex];
            if (!cell) return;
            const cellText = isPlateSearch
                ? normalise(cell.textContent)
                : stripDiacritics(cell.textContent.toLowerCase());
            row.classList.toggle('js-hidden', !cellText.includes(term));
        });
    });
}

function setupDateSearch(inputId, colIndex) {
    const input = document.getElementById(inputId);
    if (!input) return;
    input.addEventListener('change', () => {
        const target = input.value; // YYYY-MM-DD
        document.querySelectorAll('.client-table tbody tr').forEach(row => {
            const cell = row.cells[colIndex];
            if (!cell) return;
            row.classList.toggle('js-hidden', italianToISO(cell.textContent.trim()) !== target);
        });
    });
}

// "dd/mm/yyyy HH:MM" → "yyyy-mm-dd"
function italianToISO(dateStr) {
    const parts = dateStr.split(' ')[0].split('/');
    if (parts.length !== 3) return '';
    return `${parts[2]}-${parts[1].padStart(2,'0')}-${parts[0].padStart(2,'0')}`;
}

// ============================================================
//  Notes modal
// ============================================================
function bindNotesModal() {
    const modal   = document.getElementById('notesModal');
    if (!modal) return;
    const close   = modal.querySelector('.close');
    const content = document.getElementById('notesContent');

    document.querySelectorAll('.leggi-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            content.textContent = btn.dataset.notes ?? '';
            modal.classList.remove('js-hidden');
        });
    });

    close.addEventListener('click', () => modal.classList.add('js-hidden'));

    modal.addEventListener('click', e => {
        if (e.target === modal) modal.classList.add('js-hidden');
    });
}

// ============================================================
//  Delete confirmation — replaces onsubmit="return confirm(...)"
// ============================================================
function bindDeleteForms() {
    const modal       = document.getElementById('deleteConfirmModal');
    const confirmText = document.getElementById('deleteConfirmText');
    if (!modal || !confirmText) return;
 
    document.querySelectorAll('.form-delete').forEach(form => {
        if (form.dataset.bound) return;      // already wired — skip
        form.dataset.bound = '1';
 
        form.addEventListener('submit', e => {
            e.preventDefault();
 
            // Read guest name (col 3) and plate (col 4) from the row
            const row        = form.closest('tr');
            const clientName = row ? row.cells[3].textContent.trim() : '';
            const plate      = row ? row.cells[4].textContent.trim() : '';
 
            // Populate modal — always escape user data
            confirmText.innerHTML =
                '<strong>Eliminare lo stanziale ' +
                escapeHtml(clientName) +
                ' con targa ' +
                escapeHtml(plate) +
                '?</strong>';
 
            // Store reference for the confirm handler
            _pendingDeleteForm = form;
 
            // Show modal
            modal.classList.remove('js-hidden');
        });
    });
}

// ============================================================
//  Utility — HTML escaping for innerHTML writes
// ============================================================
function escapeHtml(str) {
    return String(str)
        .replace(/&/g,  '&amp;')
        .replace(/</g,  '&lt;')
        .replace(/>/g,  '&gt;')
        .replace(/"/g,  '&quot;')
        .replace(/'/g,  '&#39;');
}

// ============================================================
//  Date / time helpers
// ============================================================
function parseDateString(str) {
    const [datePart, timePart = '00:00'] = str.trim().split(' ');
    const [d, m, y] = datePart.split('/').map(Number);
    const [h, min]  = timePart.split(':').map(Number);
    return new Date(y, m - 1, d, h, min);
}

function getAccurateHours(start, end) {
    const basic      = (end - start) / 3_600_000;
    const correction = (start.getTimezoneOffset() - end.getTimezoneOffset()) / 60;
    return basic + correction;
}

// ============================================================
//  Billing calculations
//
//  9-day cycle: days 1-3 → €18/day, days 4-9 → €15/day,
//  then the cycle repeats.
//  Cycle cost: (3 × 18) + (6 × 15) = 54 + 90 = €144
// ============================================================
const CYCLE_LENGTH   = 9;
const CYCLE_COST     = 144;  // €144 per complete 9-day cycle
const RATE_FIRST     = 18;
const RATE_LATER     = 15;
const HOURLY         = 3;

function calculateBilling(hours) {
    let cost = 0;
    const days     = Math.floor(hours / 24);
    const extraHrs = hours % 24;

    for (let day = 1; day <= days; day++) {
        const cycleDay = ((day - 1) % CYCLE_LENGTH) + 1;
        cost += cycleDay <= 3 ? RATE_FIRST : RATE_LATER;
    }
    if (extraHrs > 0) {
        const nextCycleDay = (days % CYCLE_LENGTH) + 1;
        const cap = nextCycleDay <= 3 ? RATE_FIRST : RATE_LATER;
        cost += Math.min(Math.ceil(extraHrs) * HOURLY, cap);
    }
    return cost;
}

function calculateCarCharge(hours, hasCar) {
    if (!hasCar) return 0;
    let charge = 0, remaining = hours;
    while (remaining > 0) {
        charge    += remaining >= 24 ? 5 : Math.min(Math.ceil(remaining), 5);
        remaining -= 24;
    }
    return charge;
}

const AMPERS_DAILY = {
    3.5: 0, 4: 0, 5: 2, 6: 4, 7: 6, 8: 7.5,
    9: 9, 10: 10, 11: 11.5, 12: 14, 13: 16,
    14: 17.5, 15: 19, 16: 21
};

function ampersRate(corrente) { return AMPERS_DAILY[corrente] ?? 0; }

function calculateAmpersCharge(hours, corrente) {
    const daily = ampersRate(corrente);
    if (daily === 0) return 0;
    let total = 0, remaining = hours;
    while (remaining > 0) {
        total     += remaining >= 24 ? daily : Math.min(Math.ceil(remaining) * 2, daily);
        remaining -= 24;
    }
    return Math.round(total * 100) / 100;
}

// ============================================================
//  Stanziali-specific: periodic 9-day installment
//  Every complete 216-hour (9-day) cycle generates a €144
//  "da pagare" installment.
// ============================================================
function calculateDaPagare(hours) {
    const HOURS_PER_CYCLE = 216; // 9 days × 24 hours
    const completedCycles = Math.floor(hours / HOURS_PER_CYCLE);
    return completedCycles > 0 ? CYCLE_COST * completedCycles : 0;
}

// ============================================================
//  Live financial columns — Saldo / Da pagare / Totale
//
//  Saldo    = totalCost − daPagare − giàPagato
//  Totale   = saldo + daPagare  (= totalCost − giàPagato)
//
//  Rows exceeding 216 hours get .overdue-row class (CSS highlight).
// ============================================================
function updateFinancials() {
    const now = new Date();
    document.querySelectorAll('.client-table tbody tr').forEach(row => {
        const arrivalStr     = row.cells[5].textContent.trim();
        const hasCar         = !!row.querySelector('.auto-btn');
        const alreadyPaidRaw = row.cells[12].textContent.trim();
        const corrente       = parseFloat(row.cells[8].textContent.trim()) || 0;

        if (!arrivalStr) return;

        const hours       = getAccurateHours(parseDateString(arrivalStr), now);
        const totalCost   = calculateBilling(hours)
                          + calculateCarCharge(hours, hasCar)
                          + calculateAmpersCharge(hours, corrente);
        const giaPagato   = parsePaidAmount(alreadyPaidRaw);
        const daPagare    = calculateDaPagare(hours);

        const saldo  = totalCost - daPagare - giaPagato;
        const totale = saldo + daPagare;  // = totalCost - giaPagato

        // Col 10: Saldo
        row.cells[10].textContent = `€${saldo.toFixed(2)}`;

        // Col 11: Da pagare
        row.cells[11].textContent = daPagare > 0 ? `€${daPagare.toFixed(0)}` : '';

        // Col 12: Già pagato — normalise display
        row.cells[12].textContent = giaPagato > 0 ? `€${giaPagato.toFixed(2)}` : '';

        // Col 13: Totale
        row.cells[13].textContent = `€${totale.toFixed(2)}`;

        // Highlight overdue rows via CSS class (no inline style)
        row.classList.toggle('overdue-row', hours > 216);
    });
}

function parsePaidAmount(str) {
    const n = parseFloat(str.replace(/[^\d,.\-]/g, '').replace(',', '.'));
    return isNaN(n) ? 0 : n;
}

// ============================================================
//  Checkout flow — replaces onsubmit="return handleUscire(...)"
//
//  IMPORTANT: This version uses the correct 9-day billing cycle
//  in the modal breakdown — fixing the known bug where the
//  original handleUscire didn't apply the % 9 cycle reset.
// ============================================================
function bindCheckoutForms() {
    document.querySelectorAll('.form-uscire').forEach(form => {
        form.addEventListener('submit', e => handleUscire(e, form));
    });
}

function handleUscire(event, form) {
    event.preventDefault();

    const row         = form.closest('tr');
    const clientName  = row.cells[3].textContent.trim();
    const plate       = row.cells[4].textContent.trim();
    const arrivalStr  = row.cells[5].textContent.trim();
    const corrente    = parseFloat(row.cells[8].textContent.trim()) || 0;
    const hasCar      = !!row.querySelector('.auto-btn');
    const giaPagato   = parsePaidAmount(row.cells[12].textContent.trim());

    // ── Time breakdown ─────────────────────────────────────
    const now         = new Date();
    const accurateHrs = getAccurateHours(parseDateString(arrivalStr), now);
    const totalMins   = Math.floor(accurateHrs * 60);
    const totalHrs    = Math.floor(accurateHrs);
    const fullDays    = Math.floor(totalHrs / 24);
    const extraHours  = totalHrs % 24;
    const extraMins   = totalMins % 60;
    const chargeHours = extraMins > 0 ? extraHours + 1 : extraHours;

    // ── Lodging (with correct 9-day cycle) ─────────────────
    let dailyLodging = 0;
    for (let d = 1; d <= fullDays; d++) {
        const cycleDay = ((d - 1) % CYCLE_LENGTH) + 1;
        dailyLodging += cycleDay <= 3 ? RATE_FIRST : RATE_LATER;
    }
    const nextCycleDay = (fullDays % CYCLE_LENGTH) + 1;
    const nextDayRate  = nextCycleDay <= 3 ? RATE_FIRST : RATE_LATER;
    let   extraLodging = Math.min(chargeHours * HOURLY, nextDayRate);
    if (extraLodging >= nextDayRate) { dailyLodging += nextDayRate; extraLodging = 0; }
    const lodgingCost  = dailyLodging + extraLodging;

    // ── Car ────────────────────────────────────────────────
    let dailyCar = 0, extraCar = 0;
    if (hasCar) {
        dailyCar = fullDays * 5;
        extraCar = Math.min(chargeHours, 5);
        if (extraCar >= 5) { dailyCar += 5; extraCar = 0; }
    }
    const carCharge = dailyCar + extraCar;

    // ── Electric ───────────────────────────────────────────
    const daily  = ampersRate(corrente);
    let   dailyA = fullDays * daily;
    let   extraA = Math.min(chargeHours * 2, daily);
    if (extraA >= daily && daily > 0) { dailyA += daily; extraA = 0; }
    const electricCost = dailyA + extraA;

    // ── Totals ─────────────────────────────────────────────
    const grandTotal = lodgingCost + carCharge + electricCost;
    const daPagare   = calculateDaPagare(accurateHrs);
    const totalDue   = grandTotal - giaPagato;

    // ── Duration label ─────────────────────────────────────
    const duration = [
        fullDays   > 0 ? `${fullDays} giorn${fullDays !== 1 ? 'i' : 'o'}`   : '',
        extraHours > 0 ? `${extraHours} or${extraHours !== 1 ? 'e' : 'a'}`  : '',
        extraMins  > 0 ? `${extraMins} minut${extraMins !== 1 ? 'i' : 'o'}` : '',
    ].filter(Boolean).join(', ') || '< 1 minuto';

    const daysShown = n => `${n} giorn${n !== 1 ? 'i' : 'o'}`;
    const hrsShown  = n => `${n} or${n !== 1 ? 'e' : 'a'}`;

    // ── Modal HTML — user data always through escapeHtml ───
    const html = `
        <strong>FARE USCIRE ${escapeHtml(clientName)} CON TARGA ${escapeHtml(plate)}?</strong>
        <br><br>
        <strong>Durata sosta:</strong> ${escapeHtml(duration)}<br><br>

        <strong>Sosta:</strong>
        <ul>
            <li>Tariffa base: €${dailyLodging.toFixed(2)}
                (${daysShown(fullDays + (extraLodging === 0 && chargeHours > 0 ? 1 : 0))})</li>
            ${extraLodging > 0
                ? `<li>Ore extra: €${extraLodging.toFixed(2)} (${hrsShown(chargeHours)})</li>`
                : ''}
            <li><strong>Totale: €${lodgingCost.toFixed(2)}</strong></li>
        </ul>

        <strong>Costo auto:</strong>
        <ul>
            <li>Tariffa base: €${dailyCar.toFixed(2)} (${daysShown(fullDays)})</li>
            ${extraCar > 0
                ? `<li>Ore extra: €${extraCar.toFixed(2)} (${hrsShown(chargeHours)})</li>`
                : ''}
            <li><strong>Totale: €${carCharge.toFixed(2)}</strong></li>
        </ul>

        <strong>Corrente elettrica (${escapeHtml(String(corrente))}A):</strong>
        <ul>
            <li>Tariffa base: €${dailyA.toFixed(2)} (${daysShown(fullDays)})</li>
            ${extraA > 0
                ? `<li>Ore extra: €${extraA.toFixed(2)} (${hrsShown(chargeHours)})</li>`
                : ''}
            <li><strong>Totale: €${electricCost.toFixed(2)}</strong></li>
        </ul>

        <strong>Totale conto: €${grandTotal.toFixed(2)}</strong><br>
        ${daPagare > 0 ? `Rate periodiche (da pagare): €${daPagare.toFixed(0)}<br>` : ''}
        Già pagato: €${giaPagato.toFixed(2)}<br><br>
        <span class="total-due-badge">Totale da pagare: €${totalDue.toFixed(2)}</span>
    `;

    // ── Populate and show modal ────────────────────────────
    const modal       = document.getElementById('customConfirmModal');
    const cbContainer = document.getElementById('payment-method-checkboxes');
    const checkboxes  = cbContainer.querySelectorAll('input[name="payment_method"]');
    const asterisks   = cbContainer.querySelectorAll('.asterisk');

    document.getElementById('confirmationText').innerHTML = html;
    cbContainer.classList.toggle('js-hidden', totalDue <= 0);

    checkboxes.forEach(cb => { cb.checked = false; });
    asterisks.forEach(a  => a.classList.add('js-hidden'));

    // Radio-like: uncheck the others when one is selected
    checkboxes.forEach(cb => {
        cb.addEventListener('click', () => {
            checkboxes.forEach(other => { if (other !== cb) other.checked = false; });
        }, { once: false });
    });

    modal.classList.remove('js-hidden');

    // ── Confirm button ─────────────────────────────────────
    // Replace to avoid stacking listeners across multiple checkouts
    const confirmBtn   = document.getElementById('confirmBtn');
    const freshConfirm = confirmBtn.cloneNode(true);
    confirmBtn.replaceWith(freshConfirm);

    freshConfirm.addEventListener('click', () => {
        if (totalDue > 0) {
            const checked = cbContainer.querySelectorAll('input[name="payment_method"]:checked');
            if (checked.length === 0) {
                asterisks.forEach(a => a.classList.remove('js-hidden'));
                return;
            }
            asterisks.forEach(a => a.classList.add('js-hidden'));
        }

        modal.classList.add('js-hidden');

        const hidden   = document.createElement('input');
        hidden.type    = 'hidden';
        hidden.name    = 'computed_total_due';
        hidden.value   = Math.max(0, totalDue).toFixed(2);
        form.appendChild(hidden);

        submitCheckout(form);
    });

    // ── Cancel button ──────────────────────────────────────
    const cancelBtn   = document.getElementById('cancelBtn');
    const freshCancel = cancelBtn.cloneNode(true);
    cancelBtn.replaceWith(freshCancel);

    freshCancel.addEventListener('click', () => modal.classList.add('js-hidden'));
}

// ============================================================
//  AJAX checkout submission
//  Routes via stanziali_interfaccia.php dispatcher → move_to_usciti_stanziali.php
// ============================================================
function submitCheckout(form) {
    const formData = new FormData(form);
    const chosen   = document.querySelectorAll('input[name="payment_method"]:checked');

    formData.append('form_action', 'move_to_usciti');

    if (chosen.length > 0) {
        chosen.forEach(cb => formData.append('payment_method[]', cb.value));
    } else {
        formData.append('payment_method', '');
    }

    fetch('stanziali_interfaccia.php', { method: 'POST', body: formData })
        .then(res => {
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            return res.json();
        })
        .then(data => {
            if (data.success) {
                location.href = 'usciti_interfaccia.php';
            } else {
                alert(data.message || 'Errore durante il checkout.');
            }
        })
        .catch(err => {
            console.error('Checkout error:', err);
            alert('Errore di rete: ' + err.message);
        });
}