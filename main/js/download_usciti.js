'use strict';

/**
 * download_usciti.js — Area Camper Demo |
 *
 * Responsibilities:
 *   1. Cooldown timer — disables the download button for 60 s
 *      after a download and shows a live countdown.
 *   2. Prevents double-submit during form POST.
 *   3. Stripe CSV filter — client-side processing:
 *      • Parses any Stripe export CSV (any number of columns)
 *      • Filters by Captured = "true" AND Amount Refunded = 0
 *      • Converts the CSV's UTC timestamp to Italian time
 *        (Europe/Rome) so each payment lands on the same calendar
 *        day the Stripe dashboard shows
 *      • Outputs CSV with Date (dd/mm/yyyy) and Amount
 *      • From 2026-09-23 (inclusive, Italian date) subtracts the
 *        0.50 EUR reservation fee from each amount (covers Stripe costs)
 */

(function () {

    // ================================================================
    //  SECTION 1 — DB export cooldown (unchanged)
    // ================================================================

    var downloadBtn  = document.getElementById('downloadBtn');
    var cooldownMsg  = document.getElementById('cooldownMsg');
    var downloadForm = document.getElementById('downloadForm');

    if (downloadBtn && cooldownMsg && downloadForm) {

        var COOLDOWN_SECS = 60;
        var remaining     = parseInt(downloadBtn.getAttribute('data-cooldown'), 10) || 0;
        var timerInterval = null;
        var formSubmitted = false;

        function startCountdown(secs) {
            remaining = secs;
            downloadBtn.disabled = true;
            cooldownMsg.classList.remove('js-hidden');
            updateCooldownText();

            if (timerInterval) {
                clearInterval(timerInterval);
            }

            timerInterval = setInterval(function () {
                remaining--;
                if (remaining <= 0) {
                    clearInterval(timerInterval);
                    timerInterval = null;
                    downloadBtn.disabled = false;
                    cooldownMsg.classList.add('js-hidden');
                    cooldownMsg.textContent = '';
                    formSubmitted = false;
                } else {
                    updateCooldownText();
                }
            }, 1000);
        }

        function updateCooldownText() {
            cooldownMsg.textContent =
                'Prossimo download disponibile tra ' + remaining + ' second' +
                (remaining === 1 ? 'o' : 'i') + '.';
        }

        if (remaining > 0) {
            startCountdown(remaining);
        }

        downloadForm.addEventListener('submit', function (e) {
            if (formSubmitted || downloadBtn.disabled) {
                e.preventDefault();
                return;
            }
            formSubmitted = true;
            downloadBtn.disabled = true;
            setTimeout(function () {
                startCountdown(COOLDOWN_SECS);
            }, 500);
        });
    }

    // ================================================================
    //  SECTION 2 — Stripe CSV filter (client-side)
    // ================================================================

    var stripeFileInput   = document.getElementById('stripeFileInput');
    var stripeDownloadBtn = document.getElementById('stripeDownloadBtn');
    var stripeError       = document.getElementById('stripeError');
    var stripeFileName    = document.getElementById('stripeFileName');
    var stripeStats       = document.getElementById('stripeStats');
    var stripeDropZone    = document.getElementById('stripeDropZone');
    var statTotal         = document.getElementById('statTotal');
    var statKept          = document.getElementById('statKept');
    var statSkipped       = document.getElementById('statSkipped');

    if (!stripeFileInput || !stripeDownloadBtn) {
        return;
    }

    // Holds the filtered CSV blob URL for download
    var filteredBlobUrl = null;

    // ── Stripe reservation fee ──────────────────────────────
    // From this date onward (inclusive) every Stripe payment includes a
    // 0.50 EUR reservation fee that only covers Stripe costs, so it is
    // not revenue and is subtracted from the exported amount.
    // Format is ISO (YYYY-MM-DD) on purpose: ISO date strings sort
    // alphabetically in chronological order, so plain string comparison
    // (>=) is enough. The date compared against it is the ITALIAN
    // calendar date (see toRomeIsoDate), the same one Stripe shows.
    var FEE_START_DATE = '2026-09-23';
    var RESERVATION_FEE = 0.50;

    // ── Timezone ────────────────────────────────────────────
    // The Stripe CSV column "Created date (UTC)" is in UTC, while the
    // Stripe dashboard groups payments by Italian days. A payment made
    // at 00:51 Italian summer time (UTC+2) is 22:51 UTC of the PREVIOUS
    // day, so reading the UTC date directly shifts it back by one day.
    // We use the named zone "Europe/Rome" instead of a fixed +2 hours
    // because Italy alternates between UTC+1 (winter) and UTC+2
    // (summer); the browser knows these daylight-saving rules for us.
    var TIMEZONE = 'Europe/Rome';

    // Created once and reused: building a formatter is the expensive
    // part, calling .format() on it for every row is cheap.
    // The 'en-CA' locale is used only because it prints dates as
    // YYYY-MM-DD, which is the ISO shape we want.
    var romeDateFormatter = new Intl.DateTimeFormat('en-CA', {
        timeZone: TIMEZONE,
        year:     'numeric',
        month:    '2-digit',
        day:      '2-digit'
    });

    // ── CSV parser that handles quoted fields with commas ────
    // Stripe CSVs use comma as delimiter, with quoted fields
    // that may contain commas (e.g. "36,00" for European amounts).
    function parseCsvLine(line) {
        var fields = [];
        var current = '';
        var inQuotes = false;
        var i = 0;

        while (i < line.length) {
            var ch = line[i];

            if (inQuotes) {
                if (ch === '"') {
                    // Check for escaped quote ""
                    if (i + 1 < line.length && line[i + 1] === '"') {
                        current += '"';
                        i += 2;
                    } else {
                        // End of quoted field
                        inQuotes = false;
                        i++;
                    }
                } else {
                    current += ch;
                    i++;
                }
            } else {
                if (ch === '"') {
                    inQuotes = true;
                    i++;
                } else if (ch === ',') {
                    fields.push(current);
                    current = '';
                    i++;
                } else {
                    current += ch;
                    i++;
                }
            }
        }
        fields.push(current);
        return fields;
    }

    // ── Parse European decimal "36,00" → 36.00 ─────────────
    function parseEuropeanAmount(str) {
        if (!str || str.trim() === '') {
            return 0;
        }
        // "1.234,56" → "1234.56"
        var cleaned = str.trim().replace(/\./g, '').replace(',', '.');
        var val = parseFloat(cleaned);
        return isNaN(val) ? 0 : val;
    }

    // ── UTC timestamp → Italian ISO date ────────────────────
    // "2025-06-12 22:51:00" (UTC)  →  "2025-06-13" (Italian date)
    // Returns '' if the input is empty or not a valid timestamp.
    function toRomeIsoDate(utcDatetimeStr) {
        if (!utcDatetimeStr || utcDatetimeStr.trim() === '') {
            return '';
        }
        // Turn "2025-06-12 22:51:00" into "2025-06-12T22:51:00Z".
        // The "T" makes it a valid ISO string; the trailing "Z" tells
        // JavaScript the time is UTC (without it, JS would assume the
        // browser's own timezone and the conversion would be wrong).
        var d = new Date(utcDatetimeStr.trim().replace(' ', 'T') + 'Z');
        if (isNaN(d.getTime())) {
            return '';
        }
        return romeDateFormatter.format(d); // "YYYY-MM-DD" in Italian time
    }

    // ── ISO date → "dd/mm/yyyy" ─────────────────────────────
    // "2025-06-13" → "13/06/2025"
    function formatIsoAsItalian(isoDate) {
        var parts = isoDate.split('-');
        if (parts.length !== 3) {
            return isoDate; // fallback (also covers '')
        }
        return parts[2] + '/' + parts[1] + '/' + parts[0];
    }

    // ── Format number to European: 36.00 → "36,00" ─────────
    function formatEuropeanAmount(num) {
        return num.toFixed(2).replace('.', ',');
    }

    // ── Show error ──────────────────────────────────────────
    function showStripeError(msg) {
        stripeError.textContent = msg;
        stripeError.classList.remove('js-hidden');
    }

    function clearStripeError() {
        stripeError.textContent = '';
        stripeError.classList.add('js-hidden');
    }

    // ── Reset state ─────────────────────────────────────────
    function resetStripeState() {
        if (filteredBlobUrl) {
            URL.revokeObjectURL(filteredBlobUrl);
            filteredBlobUrl = null;
        }
        stripeDownloadBtn.disabled = true;
        stripeStats.classList.add('js-hidden');
        stripeFileName.classList.add('js-hidden');
        clearStripeError();
    }

    // ── Process the Stripe CSV ──────────────────────────────
    function processStripeCsv(text) {
        resetStripeState();

        var lines = text.split(/\r?\n/);

        // Remove empty trailing lines
        while (lines.length > 0 && lines[lines.length - 1].trim() === '') {
            lines.pop();
        }

        if (lines.length < 2) {
            showStripeError('Il file non contiene dati sufficienti.');
            return;
        }

        // Parse header to find column indices
        var header = parseCsvLine(lines[0]);
        var headerLower = header.map(function (h) {
            return h.trim().toLowerCase();
        });

        var idxCreated  = headerLower.indexOf('created date (utc)');
        var idxAmount   = headerLower.indexOf('amount');
        var idxCaptured = headerLower.indexOf('captured');
        var idxRefunded = headerLower.indexOf('amount refunded');

        // Validate required columns exist
        var missing = [];
        if (idxCreated  === -1) { missing.push('Created date (UTC)'); }
        if (idxAmount   === -1) { missing.push('Amount'); }
        if (idxCaptured === -1) { missing.push('Captured'); }

        if (missing.length > 0) {
            showStripeError(
                'Colonne obbligatorie non trovate: ' + missing.join(', ') +
                '. Assicurarsi di caricare un export Stripe valido.'
            );
            return;
        }

        // Process data rows
        var totalRows   = 0;
        var keptRows    = 0;
        var skippedRows = 0;
        var outputLines = [];

        // Output header (semicolon-delimited for Italian Excel)
        outputLines.push('"Data";"Importo"');

        for (var i = 1; i < lines.length; i++) {
            if (lines[i].trim() === '') {
                continue;
            }

            var fields = parseCsvLine(lines[i]);
            totalRows++;

            // Check Captured = "true" (case-insensitive)
            var captured = (fields[idxCaptured] || '').trim().toLowerCase();
            if (captured !== 'true') {
                skippedRows++;
                continue;
            }

            // Check Amount Refunded = 0 (if column exists)
            if (idxRefunded !== -1) {
                var refundedAmt = parseEuropeanAmount(fields[idxRefunded] || '');
                if (refundedAmt > 0) {
                    skippedRows++;
                    continue;
                }
            }

            // Convert the UTC timestamp to the Italian calendar date once;
            // both the output date and the fee cutoff use this same value.
            var isoDate   = toRomeIsoDate(fields[idxCreated] || '');
            var dateStr   = formatIsoAsItalian(isoDate);
            var amountVal = parseEuropeanAmount(fields[idxAmount] || '');

            // Skip zero amounts
            if (amountVal <= 0) {
                skippedRows++;
                continue;
            }

            // Subtract the reservation fee for payments on/after FEE_START_DATE.
            // Both sides are YYYY-MM-DD strings, so >= compares chronologically.
            if (isoDate >= FEE_START_DATE) {
                amountVal -= RESERVATION_FEE;
            }

            var amountStr = formatEuropeanAmount(amountVal);

            outputLines.push('"' + dateStr + '";"' + amountStr + '"');
            keptRows++;
        }

        if (keptRows === 0) {
            showStripeError('Nessun pagamento con Captured = true trovato nel file.');
            return;
        }

        // Show stats
        statTotal.textContent   = 'Totale righe: ' + totalRows;
        statKept.textContent    = 'Incluse: ' + keptRows;
        statSkipped.textContent = 'Escluse: ' + skippedRows;
        stripeStats.classList.remove('js-hidden');

        // Build CSV blob with UTF-8 BOM
        var bom = '﻿';
        var csvContent = bom + outputLines.join('\r\n') + '\r\n';
        var blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8' });

        filteredBlobUrl = URL.createObjectURL(blob);
        stripeDownloadBtn.disabled = false;
    }

    // ── Handle file selection ───────────────────────────────
    function handleFile(file) {
        resetStripeState();

        if (!file) {
            return;
        }

        // Validate file type
        var name = file.name.toLowerCase();
        if (!name.endsWith('.csv')) {
            showStripeError('Selezionare un file .csv valido.');
            return;
        }

        // Show file name
        stripeFileName.textContent = file.name;
        stripeFileName.classList.remove('js-hidden');

        // Read and process
        var reader = new FileReader();
        reader.onload = function (e) {
            processStripeCsv(e.target.result);
        };
        reader.onerror = function () {
            showStripeError('Errore durante la lettura del file.');
        };
        reader.readAsText(file, 'UTF-8');
    }

    // ── File input change event ─────────────────────────────
    stripeFileInput.addEventListener('change', function () {
        if (this.files && this.files[0]) {
            handleFile(this.files[0]);
        }
    });

    // ── Drag & drop ─────────────────────────────────────────
    if (stripeDropZone) {
        stripeDropZone.addEventListener('dragover', function (e) {
            e.preventDefault();
            e.stopPropagation();
            this.classList.add('drag-over');
        });

        stripeDropZone.addEventListener('dragleave', function (e) {
            e.preventDefault();
            e.stopPropagation();
            this.classList.remove('drag-over');
        });

        stripeDropZone.addEventListener('drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            this.classList.remove('drag-over');

            var files = e.dataTransfer && e.dataTransfer.files;
            if (files && files[0]) {
                // Update the visual file input reference
                stripeFileInput.files = files;
                handleFile(files[0]);
            }
        });
    }

    // ── Download button ─────────────────────────────────────
    stripeDownloadBtn.addEventListener('click', function () {
        if (!filteredBlobUrl) {
            return;
        }

        var now = new Date();
        var pad = function (n) { return n < 10 ? '0' + n : '' + n; };
        var timestamp = now.getFullYear() +
            pad(now.getMonth() + 1) +
            pad(now.getDate()) + '_' +
            pad(now.getHours()) +
            pad(now.getMinutes()) +
            pad(now.getSeconds());

        var a = document.createElement('a');
        a.href = filteredBlobUrl;
        a.download = 'stripe_filtrato_' + timestamp + '.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    });

})();
