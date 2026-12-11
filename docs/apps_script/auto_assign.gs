/**
 * auto_assign.gs — Google Apps Script that calls the pitch engine every 15 minutes.
 *
 * Reference copy for the repository. The real script lives in its OWN Apps Script project (separate
 * from the Gmail one, so a failure or a quota problem in one cannot stop the other). The secret is
 * NOT in this file: it is stored in Script Properties.
 *
 * Setup, once:
 *   1. script.google.com -> New project -> paste this file.
 *   2. Project Settings -> Script Properties -> add three properties:
 *        AUTOASSIGN_URL     https://<your domain>/<path to main>/api/auto_assign.php   (must start with https://)
 *                           e.g. https://example.com/gestionale/main/api/auto_assign.php
 *                           Use the folder name the site has TODAY: if the folder is renamed, change this too.
 *        AUTOASSIGN_SECRET  the 64 hex characters that are also in automation.env on the server
 *        ALERT_EMAIL        address that receives the failure alert
 *      Create the secret with:  php -r "echo bin2hex(random_bytes(32));"
 *   3. Run runAutoAssign once by hand (Run button) and read the log: it should print "ok".
 *      Google asks you to authorise the script the first time (external requests, email).
 *   4. Run installTrigger once. From then on Google calls runAutoAssign every 15 minutes.
 *
 * What the server needs from each request, and why (details: app/includes/automation.php):
 *   - a JSON body {ts, nonce}: ts = now in seconds (must be within 5 minutes of the server clock),
 *     nonce = a random id the server accepts only once;
 *   - a header X-Signature = HMAC-SHA256 of that exact body, keyed with the secret.
 */

// After this many failures in a row, send ONE alert email. A single failed run is normal (network hiccup,
// server restarting); the next run, 15 minutes later, repairs it.
var ALERT_AFTER_FAILURES = 3;

function runAutoAssign() {
  var props  = PropertiesService.getScriptProperties();
  var url    = props.getProperty('AUTOASSIGN_URL');
  var secret = props.getProperty('AUTOASSIGN_SECRET');

  var body = JSON.stringify({
    ts:    Math.floor(Date.now() / 1000),
    nonce: Utilities.getUuid(),
  });

  // The signature is computed over the SAME string that is sent. Do not build the payload twice.
  var signature = hmacHex_(body, secret);

  var status = 0;
  var detail = '';
  try {
    var res = UrlFetchApp.fetch(url, {
      method: 'post',
      contentType: 'application/json',
      payload: body,
      headers: { 'X-Signature': signature },
      muteHttpExceptions: true,    // return the status code instead of throwing on 4xx / 5xx
      followRedirects: false,      // a redirect would turn the POST into a GET; fail visibly instead
    });
    status = res.getResponseCode();
    detail = res.getContentText().substring(0, 300);   // the server sends counts only, never secrets
  } catch (e) {
    detail = 'fetch error: ' + e;
  }

  // 200 = run done (also when the server answered "busy": another run was already working).
  // 429 = "a run started less than 60 seconds ago": the work is already done, typically because the manager
  // just pressed "Alloca piazzole" on the map. That is not a failure and must not count towards the alert.
  var ok = (status === 200 || status === 429);
  console.log((ok ? 'ok ' : 'FAILED ') + status + ' ' + detail);   // never log the secret or the signature
  trackResult_(ok, status, detail);
}

/** HMAC-SHA256 as 64 lowercase hex characters, the format the server compares against. */
function hmacHex_(message, secret) {
  var bytes = Utilities.computeHmacSha256Signature(message, secret);
  // Apps Script returns SIGNED bytes (-128..127). "& 0xff" turns each into 0..255 so that the hex text
  // equals PHP's hash_hmac() output.
  return bytes.map(function (b) { return ('0' + (b & 0xff).toString(16)).slice(-2); }).join('');
}

/** Count consecutive failures; email once when the threshold is reached and once when it recovers. */
function trackResult_(ok, status, detail) {
  var props    = PropertiesService.getScriptProperties();
  var failures = Number(props.getProperty('CONSECUTIVE_FAILURES') || 0);
  var to       = props.getProperty('ALERT_EMAIL');

  if (ok) {
    if (failures >= ALERT_AFTER_FAILURES && to) {
      MailApp.sendEmail(to, 'Gestionale: assegnazione piazzole di nuovo attiva',
        'Dopo ' + failures + ' errori consecutivi l\'esecuzione automatica funziona di nuovo.');
    }
    props.setProperty('CONSECUTIVE_FAILURES', '0');
    return;
  }

  failures += 1;
  props.setProperty('CONSECUTIVE_FAILURES', String(failures));
  if (failures === ALERT_AFTER_FAILURES && to) {
    MailApp.sendEmail(to, 'Gestionale: assegnazione piazzole NON funziona',
      'L\'esecuzione automatica ha fallito ' + failures + ' volte di seguito (circa ' + (failures * 15) + ' minuti).\n' +
      'Ultimo codice HTTP: ' + status + '\nRisposta: ' + detail + '\n\n' +
      'Dettagli sul server: tabella auto_assign_log e log errori del server web.');
  }
}

/** Run once by hand. Removes old copies first so the timer is never installed twice. */
function installTrigger() {
  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (t.getHandlerFunction() === 'runAutoAssign') {
      ScriptApp.deleteTrigger(t);
    }
  });
  ScriptApp.newTrigger('runAutoAssign').timeBased().everyMinutes(15).create();
}
