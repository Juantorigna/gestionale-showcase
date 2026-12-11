'use strict';

/**
 * login.js — Area Camper Demo |
 *
 * Responsibilities:
 *   1. Password show/hide toggle with ARIA state management.
 *   2. Clear password field when page is restored from bfcache
 *      (browser back/forward cache) to prevent credential leaks.
 */

(function () {

    // ── Password visibility toggle ────────────────────────────────────────
    var pwField  = document.getElementById('password');
    var pwToggle = document.getElementById('pw-toggle');

    if (pwField && pwToggle) {

        pwToggle.addEventListener('click', function () {
            var isHidden = (pwField.type === 'password');

            pwField.type = isHidden ? 'text' : 'password';

            // Update the visible icon
            var icon = pwToggle.querySelector('[aria-hidden]');
            if (icon) {
                icon.textContent = isHidden ? '🔒' : '👁';
            }

            // Update accessible label and pressed state
            pwToggle.setAttribute('aria-label',   isHidden ? 'Nascondi password' : 'Mostra password');
            pwToggle.setAttribute('aria-pressed',  isHidden ? 'true'              : 'false');
        });
    }

    // ── Clear sensitive fields on bfcache restore ─────────────────────────
    // Without this, pressing "Back" after logout could expose a filled form.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            if (pwField)  pwField.value  = '';
            var userField = document.getElementById('username');
            if (userField) userField.value = '';
        }
    });

})();