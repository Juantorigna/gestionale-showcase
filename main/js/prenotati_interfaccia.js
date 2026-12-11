'use strict';

// ============================================================
//  prenotati_interfaccia.js —
//
//  Unlike interfaccia.js (client-side DOM filtering), search
//  here is fully server-side: every search keystroke / date
//  selection issues a fetch() to prenotati_interfaccia.php?ajax=1
//  and replaces the tbody with the returned rows.
//
//  Zero inline handlers (onclick / onsubmit).
//  All show/hide via classList.toggle('js-hidden').
//
//  Delete flow:
//    • Clicking Elimina intercepts form submit.
//    • A custom modal shows the guest name + plate from the
//      form's data-name / data-plate attributes.
//    • Confirming calls form.submit() programmatically.
//    • Cancelling closes the modal without side-effects.
//    • pendingDeleteForm stores the reference between the two events.
// ============================================================

const BATCH_SIZE = 20;

// Track current search state so "Carica altri" knows what to append
let searchState = {
    search:   '',
    searchBy: '',
    today:    false,
    offset:   BATCH_SIZE,   // first batch already in the DOM
};

// Holds the form whose submission is awaiting modal confirmation
let pendingDeleteForm = null;

document.addEventListener('DOMContentLoaded', () => {

    bindNavButtons();
    bindSearchToggles();
    bindNameSearch();
    bindTargaSearch();
    bindCodiceSearch();
    bindArrivalDateOptions();
    bindTodayButton();
    bindLoadMore();
    bindNotesModal();
    bindDeleteModal();   // wire confirm/cancel buttons once
    bindDeleteForms();   // wire .form-delete rows already in the DOM

});

// ============================================================
//  Navigation — [data-href] buttons
// ============================================================
function bindNavButtons() {
    document.querySelectorAll('button[data-href]').forEach(btn => {
        btn.addEventListener('click', () => { location.href = btn.dataset.href; });
    });
}

// ============================================================
//  Search input toggles — [data-search-toggle] header buttons
//
//  Clicking a header button shows its input and hides everything
//  else (other search inputs, date pop-over, date pickers).
// ============================================================
function bindSearchToggles() {
    document.querySelectorAll('button[data-search-toggle]').forEach(btn => {
        btn.addEventListener('click', () => {
            const inputId = btn.dataset.searchToggle;
            const el      = document.getElementById(inputId);
            if (!el) return;
            const wasHidden = el.classList.contains('js-hidden');

            collapseAllSearchUI();

            if (wasHidden) {
                el.classList.remove('js-hidden');
                el.focus();
            }
        });
    });
}

/** Hide every search input and the date pop-over. */
function collapseAllSearchUI() {
    ['nameSearchInput', 'targaSearchInput', 'codicePrenotazioneSearchInput',
     'singleDateWrapper', 'dateRangePicker', 'arrivoOptions']
        .forEach(id => {
            const el = document.getElementById(id);
            if (el) el.classList.add('js-hidden');
        });
}

// ============================================================
//  Core search dispatcher
//  Fires an AJAX request, replaces tbody, resets offset.
// ============================================================
function doSearch(search, searchBy) {
    searchState.search   = search;
    searchState.searchBy = searchBy;
    searchState.today    = false;
    searchState.offset   = BATCH_SIZE;

    fetchRows({ search, searchBy, offset: 0, limit: BATCH_SIZE }, html => {
        replaceTbody(html);
        document.getElementById('loadMoreBtn')
            .classList.toggle('js-hidden', rowCount(html) < BATCH_SIZE);
    });
}

// ============================================================
//  Individual search bindings
// ============================================================
function bindNameSearch() {
    const input = document.getElementById('nameSearchInput');
    if (!input) return;
    let timer;
    input.addEventListener('keyup', () => {
        clearTimeout(timer);
        timer = setTimeout(() => doSearch(input.value.trim(), 'name'), 300);
    });
}

function bindTargaSearch() {
    const input = document.getElementById('targaSearchInput');
    if (!input) return;
    let timer;
    input.addEventListener('keyup', () => {
        clearTimeout(timer);
        timer = setTimeout(() => doSearch(input.value.trim(), 'targa'), 300);
    });
}

function bindCodiceSearch() {
    const input = document.getElementById('codicePrenotazioneSearchInput');
    if (!input) return;
    let timer;
    input.addEventListener('keyup', () => {
        clearTimeout(timer);
        timer = setTimeout(() => doSearch(input.value.trim(), 'reservation'), 300);
    });
}

// ============================================================
//  Arrival date search — pop-over with two modes
// ============================================================
function bindArrivalDateOptions() {
    const arrivoBtn = document.getElementById('arrivoButton');
    const options   = document.getElementById('arrivoOptions');
    if (!arrivoBtn || !options) return;

    arrivoBtn.addEventListener('click', () => {
        const wasHidden = options.classList.contains('js-hidden');
        collapseAllSearchUI();
        if (wasHidden) {
            const rect = arrivoBtn.getBoundingClientRect();
            options.style.top  = (rect.bottom + window.scrollY + 4) + 'px';
            options.style.left = rect.left + 'px';
            options.classList.remove('js-hidden');
        }
    });

    document.getElementById('exactDayBtn').addEventListener('click', () => {
        options.classList.add('js-hidden');
        const wrapper = document.getElementById('singleDateWrapper');
        wrapper.classList.remove('js-hidden');
        document.getElementById('arrivalDateSearchInput').focus();
    });

    document.getElementById('rangeBtn').addEventListener('click', () => {
        options.classList.add('js-hidden');
        const picker = document.getElementById('dateRangePicker');
        picker.classList.remove('js-hidden');
        document.getElementById('startDate').focus();
    });

    document.getElementById('cercaSingolo').addEventListener('click', () => {
        const date = document.getElementById('arrivalDateSearchInput').value.trim();
        if (date) doSearch(date, 'arrival');
    });

    document.getElementById('cerca').addEventListener('click', () => {
        const start = document.getElementById('startDate').value.trim();
        const end   = document.getElementById('endDate').value.trim();
        if (start && end) doSearch(`${start}_to_${end}`, 'arrival');
    });
}

// ============================================================
//  Today button — filters by creation date = today
// ============================================================
function bindTodayButton() {
    const btn = document.getElementById('todayBtn');
    if (!btn) return;
    btn.addEventListener('click', () => {
        searchState.search   = '';
        searchState.searchBy = '';
        searchState.today    = true;
        searchState.offset   = 0;

        fetchRows({ today: '1', offset: 0, limit: 999 }, html => {
            replaceTbody(html);
            document.getElementById('loadMoreBtn').classList.add('js-hidden');
        });
    });
}

// ============================================================
//  Load more — appends next page to tbody
// ============================================================
function bindLoadMore() {
    const btn = document.getElementById('loadMoreBtn');
    if (!btn) return;
    btn.addEventListener('click', () => {
        fetchRows({
            search:   searchState.search,
            searchBy: searchState.searchBy,
            today:    searchState.today ? '1' : '',
            offset:   searchState.offset,
            limit:    BATCH_SIZE,
        }, html => {
            if (!html.trim()) {
                btn.classList.add('js-hidden');
                return;
            }
            document.querySelector('.client-table tbody')
                .insertAdjacentHTML('beforeend', html);
            searchState.offset += BATCH_SIZE;
            bindDynamicHandlers();
        });
    });
}

// ============================================================
//  Notes modal
// ============================================================
function bindNotesModal() {
    const modal   = document.getElementById('notesModal');
    if (!modal) return;
    const close   = modal.querySelector('.close');
    const content = document.getElementById('notesContent');

    bindNotesButtons(modal, content);

    close.addEventListener('click', () => modal.classList.add('js-hidden'));
    modal.addEventListener('click', e => {
        if (e.target === modal) modal.classList.add('js-hidden');
    });
}

/** Bind .leggi-btn buttons — called after every tbody refresh. */
function bindNotesButtons(modal, content) {
    modal   = modal   ?? document.getElementById('notesModal');
    content = content ?? document.getElementById('notesContent');
    document.querySelectorAll('.leggi-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            content.textContent = btn.dataset.notes ?? '';
            modal.classList.remove('js-hidden');
        });
    });
}

// ============================================================
//  Delete confirmation modal — wired once at DOMContentLoaded
//
//  bindDeleteModal() registers the confirm and cancel buttons.
//  bindDeleteForms() attaches the submit interceptor to every
//  .form-delete currently in the DOM.  bindDynamicHandlers()
//  calls bindDeleteForms() again for rows inserted later by
//  "Carica altri" — the dataset.bound guard prevents duplicates.
// ============================================================
function bindDeleteModal() {
    const modal      = document.getElementById('deleteConfirmModal');
    const confirmBtn = document.getElementById('deleteConfirmBtn');
    const cancelBtn  = document.getElementById('deleteCancelBtn');
    if (!modal || !confirmBtn || !cancelBtn) return;

    confirmBtn.addEventListener('click', () => {
        modal.classList.add('js-hidden');
        if (pendingDeleteForm) {
            pendingDeleteForm.submit();
            pendingDeleteForm = null;
        }
    });

    cancelBtn.addEventListener('click', () => {
        modal.classList.add('js-hidden');
        pendingDeleteForm = null;
    });

    // Close on backdrop click
    modal.addEventListener('click', e => {
        if (e.target === modal) {
            modal.classList.add('js-hidden');
            pendingDeleteForm = null;
        }
    });
}

function bindDeleteForms() {
    const modal      = document.getElementById('deleteConfirmModal');
    const nameEl     = document.getElementById('deleteModalName');
    const plateEl    = document.getElementById('deleteModalPlate');
    if (!modal || !nameEl || !plateEl) return;

    document.querySelectorAll('.form-delete').forEach(form => {
        // Skip forms already bound — prevents duplicate listeners on "Carica altri"
        if (form.dataset.bound) return;
        form.dataset.bound = '1';

        form.addEventListener('submit', e => {
            e.preventDefault();
            pendingDeleteForm   = form;
            nameEl.textContent  = form.dataset.name  || '—';
            plateEl.textContent = form.dataset.plate || '—';
            modal.classList.remove('js-hidden');
        });
    });
}

// ============================================================
//  Dynamic handler rebinding
//  Called after any DOM insertion (load more, search refresh).
// ============================================================
function bindDynamicHandlers() {
    bindNotesButtons();
    bindDeleteForms();
}

// ============================================================
//  Fetch helper
// ============================================================
/**
 * @param {object}   params   — key/value pairs merged into URLSearchParams
 * @param {function} callback — receives the response text string
 */
function fetchRows(params, callback) {
    const qs = new URLSearchParams({ ajax: '1' });
    Object.entries(params).forEach(([k, v]) => {
        if (v !== '' && v !== null && v !== undefined) qs.set(k, String(v));
    });

    fetch('prenotati_interfaccia.php?' + qs.toString())
        .then(res => {
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            return res.text();
        })
        .then(callback)
        .catch(err => console.error('[prenotati_interfaccia] fetch error:', err));
}

// ============================================================
//  DOM helpers
// ============================================================
/** Replace tbody content and re-bind all dynamic handlers. */
function replaceTbody(html) {
    document.querySelector('.client-table tbody').innerHTML = html;
    bindDynamicHandlers();
}

/**
 * Count <tr> elements in an HTML string.
 * Used to decide whether there are more rows to load.
 */
function rowCount(html) {
    const tmp = document.createElement('table');
    tmp.innerHTML = '<tbody>' + html + '</tbody>';
    return tmp.querySelectorAll('tr').length;
}