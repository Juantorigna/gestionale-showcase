// ============================================================
//  billing.js — shared tariff engine for REGISTRATI / PRENOTATI
//  Load this script BEFORE any page script that uses window.Billing.
//
//  Three tariff models, picked by a record's `Timestamp`
//  (the date the registration/reservation was created):
//
//      Timestamp <  BILLING_CUTOFF            → LEGACY_MODEL  (18/15 cycle)
//      BILLING_CUTOFF <= Timestamp < CUTOFF_2 → FLAT_MODEL    (flat 18)
//      Timestamp >= BILLING_CUTOFF_2          → FLAT_20_MODEL (flat 20,
//                                               new electricity prices)
//
//  Stanziali do NOT use this file's models: stanziali.js,
//  edit_stanziali.js and stanziali_interfaccia.js keep their own
//  hardcoded 18/15 billing.
// ============================================================
(function (global) {
    'use strict';

    // ------------------------------------------------------------
    // Cutoff dates, compared against a record's `Timestamp`.
    // A record created ON a cutoff day belongs to the newer model
    // (the comparison is "strictly before → older model").
    // ------------------------------------------------------------
    // PLACEHOLDER — set to the real cutoff date before deploying.
    var BILLING_CUTOFF   = '2026-10-01';   // legacy 18/15 → flat 18
    var BILLING_CUTOFF_2 = '2026-11-20';   // flat 18      → flat 20

    var HOURLY_RATE  = 3;
    var CYCLE_LENGTH = 9;

    var LEGACY_MODEL = {
        name: 'legacy',
        HOURLY_RATE: HOURLY_RATE,
        // dayIndex is 0-based: 0 = first day of the stay
        dayRate: function (dayIndex) {
            var cycleDay = dayIndex % CYCLE_LENGTH;
            return cycleDay < 3 ? 18 : 15;
        },
        // null = this model has no electricity table here: each page
        // keeps running its own historical electricity code, untouched.
        AMPERS_DAILY:  null,
        AMPERS_HOURLY: null,
        INSTALLMENT_HOURS: CYCLE_LENGTH * 24, // 216h
        INSTALLMENT_COST:  144                 // 3×18 + 6×15
    };

    var FLAT_MODEL = {
        name: 'flat',
        HOURLY_RATE: HOURLY_RATE,
        dayRate: function () {
            return 18;
        },
        AMPERS_DAILY:  null,   // historical page code, see LEGACY_MODEL
        AMPERS_HOURLY: null,
        // PLACEHOLDER — installment cadence/amount under the flat
        // rate not yet decided. 162 = 9 × 18 if the 9-day/216h
        // cadence is kept as-is.
        INSTALLMENT_HOURS: CYCLE_LENGTH * 24,
        INSTALLMENT_COST:  162
    };

    // ------------------------------------------------------------
    // FLAT_20_MODEL — prices valid from BILLING_CUTOFF_2 (included)
    //   Camper/Caravan : 20 €/24h, partial day 3 €/h capped at 20 €
    //   Electricity    : 4A 0 €, 7A 5 €, 10A 10 € per 24h,
    //                    partial day 2 €/h capped at that daily rate
    //   Car/Trailer    : 5 €/24h (unchanged, handled by each page)
    // ------------------------------------------------------------
    var FLAT_20_MODEL = {
        name: 'flat20',
        HOURLY_RATE: HOURLY_RATE,
        dayRate: function () {
            return 20;
        },
        // Amperes → € per full 24h. Any value not listed costs 0
        // (the forms only offer 4 / 7 / 10 or "-").
        AMPERS_DAILY:  { 4: 0, 7: 5, 10: 10 },
        AMPERS_HOURLY: 2,
        // Not used by registrati (only stanziali have installments,
        // and they don't use this file). Kept so every model has the
        // same shape. 180 = 9 × 20.
        INSTALLMENT_HOURS: CYCLE_LENGTH * 24,
        INSTALLMENT_COST:  180
    };

    // ------------------------------------------------------------
    // parseRecordDate — accepts a Date, 'YYYY-MM-DD', or
    // 'YYYY-MM-DD HH:MM:SS' (MySQL DATE/DATETIME string forms).
    // ------------------------------------------------------------
    function parseRecordDate(value) {
        if (value instanceof Date) return value;
        if (!value) return null;
        var datePart = String(value).trim().split(' ')[0];
        var parts = datePart.split('-');
        if (parts.length !== 3) return null;
        var y = Number(parts[0]), m = Number(parts[1]), d = Number(parts[2]);
        return new Date(y, m - 1, d);
    }

    // ------------------------------------------------------------
    // getTariffModel — pick the model from a record's Timestamp.
    // Checks go from oldest to newest; the first match wins.
    // A missing/unreadable Timestamp falls back to LEGACY_MODEL so
    // an old record is never charged a newer price by accident.
    // ------------------------------------------------------------
    function getTariffModel(timestamp) {
        var recordDate  = parseRecordDate(timestamp);
        var cutoffDate  = parseRecordDate(BILLING_CUTOFF);
        var cutoff2Date = parseRecordDate(BILLING_CUTOFF_2);

        if (!recordDate || recordDate < cutoffDate) return LEGACY_MODEL;
        if (recordDate < cutoff2Date)               return FLAT_MODEL;
        return FLAT_20_MODEL;
    }

    // ------------------------------------------------------------
    // calculateDailyRate — full-day price for the day starting at
    // hoursElapsed into the stay. Mirrors the old per-file function,
    // parameterized by model instead of a hardcoded cycle.
    // ------------------------------------------------------------
    function calculateDailyRate(hoursElapsed, model) {
        var dayIndex = Math.floor(hoursElapsed / 24);
        return model.dayRate(dayIndex);
    }

    // ------------------------------------------------------------
    // calculateAdditionalHoursRate — partial-day charge, capped at
    // that day's full rate (equivalent to the old maxHoursBeforeFullRate
    // check, since hours × HOURLY_RATE only ever reaches the full-day
    // price at the same threshold).
    // ------------------------------------------------------------
    function calculateAdditionalHoursRate(hoursElapsed, additionalHours, model) {
        var dayIndex    = Math.floor(hoursElapsed / 24);
        var fullDayRate = model.dayRate(dayIndex);
        return Math.min(additionalHours * model.HOURLY_RATE, fullDayRate);
    }

    // ------------------------------------------------------------
    // calculateBilling — dashboard-style total lodging cost for a
    // running stay of `hours` length.
    // ------------------------------------------------------------
    function calculateBilling(hours, model) {
        var cost     = 0;
        var days     = Math.floor(hours / 24);
        var extraHrs = hours % 24;

        for (var dayIndex = 0; dayIndex < days; dayIndex++) {
            cost += model.dayRate(dayIndex);
        }
        if (extraHrs > 0) {
            var cap = model.dayRate(days);
            cost += Math.min(Math.ceil(extraHrs) * model.HOURLY_RATE, cap);
        }
        return cost;
    }

    // ------------------------------------------------------------
    // Electricity — only for models that carry AMPERS_DAILY.
    // Pages check `model.AMPERS_DAILY` first: when it is null they
    // run their own historical electricity code instead.
    // ------------------------------------------------------------

    // Price of one full 24h of electricity at `corrente` amperes.
    function calculateAmpersDaily(corrente, model) {
        var rate = model.AMPERS_DAILY[corrente];
        return typeof rate === 'number' ? rate : 0;
    }

    // Price of a partial day (`hours` < 24): AMPERS_HOURLY €/h,
    // never more than the full-day price for that amperage.
    function calculateAmpersExtra(hours, corrente, model) {
        var daily = calculateAmpersDaily(corrente, model);
        return Math.min(Math.ceil(hours) * model.AMPERS_HOURLY, daily);
    }

    // ------------------------------------------------------------
    // updateCorrenteLabels - rewrite the "EUR" part of the Corrente
    // <option>s ("7 - 1.61Kw - 5EUR") so the dropdown shows the
    // price of the model in use. The PHP pages print the NEW prices
    // as default; models without their own table (legacy, flat 18,
    // and null = stanziali) get the old prices below.
    // ------------------------------------------------------------
    var OLD_AMPERS_PRICES = { 4: 0, 7: 6, 10: 10 };

    function updateCorrenteLabels(selectEl, model) {
        if (!selectEl) return;
        var prices = (model && model.AMPERS_DAILY) ? model.AMPERS_DAILY : OLD_AMPERS_PRICES;
        var options = selectEl.options;
        for (var i = 0; i < options.length; i++) {
            var opt = options[i];
            if (!Object.prototype.hasOwnProperty.call(prices, opt.value)) continue;
            // Replace the trailing "<number>EUR" with this model's price
            opt.textContent = opt.textContent.replace(/[\d.,]+\s*\u20ac\s*$/,
                prices[opt.value] + '\u20ac');
        }
    }

    // ------------------------------------------------------------
    // calculateCarCharge — identical under every model, unchanged
    // from the existing implementation.
    // ------------------------------------------------------------
    function calculateCarCharge(hours, hasCar) {
        if (!hasCar) return 0;
        var charge    = 0;
        var remaining = hours;
        while (remaining > 0) {
            charge    += remaining >= 24 ? 5 : Math.min(Math.ceil(remaining), 5);
            remaining -= 24;
        }
        return charge;
    }

    // ------------------------------------------------------------
    // calculateDaPagare — periodic installment (kept for API
    // compatibility; stanziali pages use their own copy).
    // ------------------------------------------------------------
    function calculateDaPagare(hours, model) {
        var completedCycles = Math.floor(hours / model.INSTALLMENT_HOURS);
        return completedCycles > 0 ? model.INSTALLMENT_COST * completedCycles : 0;
    }

    global.Billing = {
        getTariffModel:               getTariffModel,
        calculateDailyRate:           calculateDailyRate,
        calculateAdditionalHoursRate: calculateAdditionalHoursRate,
        calculateBilling:             calculateBilling,
        calculateAmpersDaily:         calculateAmpersDaily,
        calculateAmpersExtra:         calculateAmpersExtra,
        updateCorrenteLabels:         updateCorrenteLabels,
        calculateCarCharge:           calculateCarCharge,
        calculateDaPagare:            calculateDaPagare
    };

})(window);
