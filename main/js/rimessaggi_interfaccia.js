'use strict';
let _pendingDeleteForm = null;

// ============================================================
//  rimessaggi_interfaccia.js — Storage / garage dashboard
//  Version : 4.1
//
//  Column index map (0-based):
//    0  #
//    1  Categoria
//    2  Nazionalità
//    3  Nominativo       ← nameSearch
//    4  Targa            ← targaSearch
//    5  Arrivo           ← dateSearch
//    6  Uscita
//    7  Piazzola
//    8  Corrente
//    9  Note / Auto      ← hasCar detection (.auto-btn)
//   10  Fai uscire
//   11  Azioni
//
//  Billing is NOT automated for rimessaggi — pricing is custom
//  and tracked manually via the Notes field.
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
    bindDeleteModal();

});

function bindDeleteModal() {
    const modal     = document.getElementById('deleteConfirmModal');
    const confirmEl = document.getElementById('deleteConfirmBtn');
    const cancelEl  = document.getElementById('deleteCancelBtn');
    if (!modal || !confirmEl || !cancelEl) return;

    confirmEl.addEventListener('click', () => {
        modal.classList.add('js-hidden');
        if (_pendingDeleteForm) {
            _pendingDeleteForm.submit();
            _pendingDeleteForm = null;
        }
    });

    cancelEl.addEventListener('click', () => {
        modal.classList.add('js-hidden');
        _pendingDeleteForm = null;
    });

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

function normalise(str) {
    return str.toLowerCase().replace(/[\s\-]/g, '');
}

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
        const target = input.value;
        document.querySelectorAll('.client-table tbody tr').forEach(row => {
            const cell = row.cells[colIndex];
            if (!cell) return;
            row.classList.toggle('js-hidden', italianToISO(cell.textContent.trim()) !== target);
        });
    });
}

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
//  Delete confirmation
// ============================================================
function bindDeleteForms() {
    const modal       = document.getElementById('deleteConfirmModal');
    const confirmText = document.getElementById('deleteConfirmText');
    if (!modal || !confirmText) return;

    document.querySelectorAll('.form-delete').forEach(form => {
        if (form.dataset.bound) return;
        form.dataset.bound = '1';

        form.addEventListener('submit', e => {
            e.preventDefault();

            const row        = form.closest('tr');
            const clientName = row ? row.cells[3].textContent.trim() : '';
            const plate      = row ? row.cells[4].textContent.trim() : '';

            confirmText.innerHTML =
                '<strong>Eliminare il rimessaggio ' +
                escapeHtml(clientName) +
                ' con targa ' +
                escapeHtml(plate) +
                '?</strong>';

            _pendingDeleteForm = form;
            modal.classList.remove('js-hidden');
        });
    });
}

function escapeHtml(str) {
    return String(str)
        .replace(/&/g,  '&amp;')
        .replace(/</g,  '&lt;')
        .replace(/>/g,  '&gt;')
        .replace(/"/g,  '&quot;')
        .replace(/'/g,  '&#39;');
}

// ============================================================
//  Checkout flow — simple confirmation (no automated billing)
//
//  Rimessaggi pricing is custom and tracked in Notes.
//  The modal confirms name/plate and asks for payment method.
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

    const html = `
        <strong>FARE USCIRE ${escapeHtml(clientName)} CON TARGA ${escapeHtml(plate)}?</strong>
    `;

    const modal       = document.getElementById('customConfirmModal');
    const cbContainer = document.getElementById('payment-method-checkboxes');
    const checkboxes  = cbContainer.querySelectorAll('input[name="payment_method"]');
    const asterisks   = cbContainer.querySelectorAll('.asterisk');

    document.getElementById('confirmationText').innerHTML = html;
    cbContainer.classList.remove('js-hidden');

    checkboxes.forEach(cb => { cb.checked = false; });
    asterisks.forEach(a  => a.classList.add('js-hidden'));

    checkboxes.forEach(cb => {
        cb.addEventListener('click', () => {
            checkboxes.forEach(other => { if (other !== cb) other.checked = false; });
        }, { once: false });
    });

    modal.classList.remove('js-hidden');

    // ── Confirm button ─────────────────────────────────────
    const confirmBtn   = document.getElementById('confirmBtn');
    const freshConfirm = confirmBtn.cloneNode(true);
    confirmBtn.replaceWith(freshConfirm);

    freshConfirm.addEventListener('click', () => {
        const checked = cbContainer.querySelectorAll('input[name="payment_method"]:checked');
        if (checked.length === 0) {
            asterisks.forEach(a => a.classList.remove('js-hidden'));
            return;
        }
        asterisks.forEach(a => a.classList.add('js-hidden'));

        modal.classList.add('js-hidden');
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

    fetch('rimessaggi_interfaccia.php', { method: 'POST', body: formData })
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