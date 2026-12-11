'use strict';

// ============================================================
//  usciti_interfaccia.js —
//
//  Like prenotati_interfaccia.js, all search is server-side:
//  keystrokes / date selections fire fetch() to
//  usciti_interfaccia.php?ajax=1 and replace the tbody.
//
//  Zero inline handlers (onclick / onsubmit / onkeydown).
//  All show/hide via classList.toggle('js-hidden').
//
//  "Fai rientrare" flow:
//    1. Row button carries data-registration-code + data-name.
//    2. JS stores the code in pendingRientrareCode and shows
//       the destination-choice modal.
//    3. User picks Registrati or Stanziali → location.href
//       redirects to fai_rientrare_form.php with the code
//       and destination as GET params.
//    4. fai_rientrare_form.php renders a pre-populated form;
//       on submit it atomically moves usciti → destination.
// ============================================================

const BATCH_SIZE = 20;

// Registration code of the row currently open in the rientrare modal.
let pendingRientrareCode = '';

// Track current search state so "Carica altri" knows what to append.
let searchState = {
    search:   '',
    searchBy: '',
    offset:   BATCH_SIZE,   // first batch already in the DOM
};

document.addEventListener('DOMContentLoaded', () => {

    bindNavButtons();
    bindSearchToggles();
    bindNameSearch();
    bindTargaSearch();
    bindUscitaDateSearch();
    bindLoadMore();
    bindNotesModal();
    bindRientrareModal();
    bindDynamicHandlers();   // initial rows already in DOM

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
//  Search toggles — [data-search-toggle] header buttons
//
//  Clicking a header button shows its input and collapses all
//  others (other search inputs, date wrapper).
// ============================================================
function bindSearchToggles() {
    document.querySelectorAll('button[data-search-toggle]').forEach(btn => {
        btn.addEventListener('click', () => {
            const inputId  = btn.dataset.searchToggle;
            const el       = document.getElementById(inputId);
            if (!el) return;
            const wasHidden = el.classList.contains('js-hidden');
            collapseAllSearchUI();
            if (wasHidden) {
                el.classList.remove('js-hidden');
                el.focus();
            }
        });
    });

    // "Uscita" column header — toggles the date-search row
    const uscitaBtn = document.getElementById('uscitaButton');
    if (uscitaBtn) {
        uscitaBtn.addEventListener('click', () => {
            const wrapper   = document.getElementById('singleDateWrapper');
            const wasHidden = wrapper.classList.contains('js-hidden');
            collapseAllSearchUI();
            if (wasHidden) {
                wrapper.classList.remove('js-hidden');
                document.getElementById('uscitaDateSearchInput').focus();
            }
        });
    }
}

/** Collapse every search input and the date wrapper. */
function collapseAllSearchUI() {
    ['nameSearchInput', 'targaSearchInput', 'singleDateWrapper'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.classList.add('js-hidden');
    });
}

// ============================================================
//  Core search dispatcher
//  Fires AJAX, replaces tbody, resets pagination offset.
// ============================================================
function doSearch(search, searchBy) {
    searchState.search   = search;
    searchState.searchBy = searchBy;
    searchState.offset   = BATCH_SIZE;

    fetchRows({ search, searchBy, offset: 0, limit: BATCH_SIZE }, html => {
        replaceTbody(html);
        // Hide load-more if the first batch is already exhausted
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

function bindUscitaDateSearch() {
    const input  = document.getElementById('uscitaDateSearchInput');
    const button = document.getElementById('cercaSingolo');
    if (!input || !button) return;

    // Explicit "Cerca" button
    button.addEventListener('click', () => {
        const date = input.value.trim();
        if (date) doSearch(date, 'uscita');
    });

    // Also fire immediately on date-picker change (no click needed)
    input.addEventListener('change', () => {
        const date = input.value.trim();
        if (date) doSearch(date, 'uscita');
    });
}

// ============================================================
//  Load more — appends the next page to tbody
// ============================================================
function bindLoadMore() {
    const btn = document.getElementById('loadMoreBtn');
    if (!btn) return;
    btn.addEventListener('click', () => {
        fetchRows({
            search:   searchState.search,
            searchBy: searchState.searchBy,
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

    // Bind existing rows
    bindNotesButtons(modal, content);

    close.addEventListener('click', () => modal.classList.add('js-hidden'));

    // Close on backdrop click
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
//  Rientrare modal
//
//  Row buttons carry only data-registration-code and data-name.
//  Picking a destination navigates to fai_rientrare_form.php
//  with ?registration_code=...&destination=... as GET params.
//  No form submission; no CSRF token needed in this modal.
// ============================================================
function bindRientrareModal() {
    const modal       = document.getElementById('rientrareModal');
    const nameDisplay = document.getElementById('rientrareClientName');
    const cancelBtn   = document.getElementById('rientrareCancel');

    if (!modal) return;

    bindRientrareButtons(modal, nameDisplay);

    document.getElementById('rientrareRegistrati').addEventListener('click', () => {
        if (!pendingRientrareCode) return;
        location.href = 'fai_rientrare_form.php?registration_code=' +
            encodeURIComponent(pendingRientrareCode) + '&destination=registrati';
    });

    document.getElementById('rientrareStanziali').addEventListener('click', () => {
        if (!pendingRientrareCode) return;
        location.href = 'fai_rientrare_form.php?registration_code=' +
            encodeURIComponent(pendingRientrareCode) + '&destination=stanziali';
    });

    cancelBtn.addEventListener('click', () => modal.classList.add('js-hidden'));

    // Close on backdrop click
    modal.addEventListener('click', e => {
        if (e.target === modal) modal.classList.add('js-hidden');
    });
}

/**
 * Attach click listeners to all .fai-rientrare-btn buttons.
 * Called once on page load and again after every tbody refresh.
 * Stores the registration code in pendingRientrareCode (module-level)
 * so the destination buttons can read it when clicked.
 */
function bindRientrareButtons(modal, nameDisplay) {
    modal       = modal       ?? document.getElementById('rientrareModal');
    nameDisplay = nameDisplay ?? document.getElementById('rientrareClientName');

    document.querySelectorAll('.fai-rientrare-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            pendingRientrareCode    = btn.dataset.registrationCode ?? '';
            nameDisplay.textContent = btn.dataset.name ?? '';
            modal.classList.remove('js-hidden');
        });
    });
}

// ============================================================
//  Dynamic handler rebinding
//  Called after any tbody insertion (load more, search refresh).
// ============================================================
function bindDynamicHandlers() {
    bindNotesButtons();
    bindRientrareButtons();
}

// ============================================================
//  Fetch helper
// ============================================================
/**
 * @param {object}   params   — key/value pairs merged into URLSearchParams
 * @param {function} callback — receives the response HTML string
 */
function fetchRows(params, callback) {
    const qs = new URLSearchParams({ ajax: '1' });
    Object.entries(params).forEach(([k, v]) => {
        if (v !== '' && v !== null && v !== undefined) qs.set(k, String(v));
    });

    fetch('usciti_interfaccia.php?' + qs.toString())
        .then(res => {
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            return res.text();
        })
        .then(callback)
        .catch(err => console.error('[usciti_interfaccia] fetch error:', err));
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