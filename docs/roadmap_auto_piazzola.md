# Roadmap — Automatic pitch (Piazzola) assignment

Status: planning. Assignment conditions are still to be defined (see Phase 0).

Goal: every 15 minutes, an Apps Script time trigger calls a dedicated PHP
backend that

1. assigns a `Piazzola` (1–49) to every active `prenotazioni` row that has none,
2. recomputes availability per date, and
3. writes full dates into `config2.json` (the file `bUI.php` edits and the
   public reservation form reads through `/reservations/main/config2.php`),
   so the public form stops offering them.

---

## How the pieces fit

```
 Google Apps Script                  IIS / PHP server                       MySQL
 ─────────────────                   ────────────────                       ─────
 time trigger (15 min)
   └─ runAutoAssign()
        builds JSON body {ts, nonce}
        signs it with HMAC-SHA256
        UrlFetchApp POST ──HTTPS──▶  main/api/auto_assign.php   (thin, public)
                                       │ verify method, size, signature,
                                       │ timestamp, nonce, kill switch
                                       ▼
                                     app/includes/pitch_engine.php  (logic, not web-reachable)
                                       │ 1. read occupancy  ─────────────▶ registrati, prenotazioni,
                                       │ 2. assign pitches  ◀───────────▶ stanziali, rimessaggi,
                                       │ 3. compute capacity              piazzole (new)
                                       ▼
                                     app/includes/config_store.php
                                       │ lock → read → merge → write temp → rename
                                       ▼
                                     reservations/app/config2.json
        ◀── JSON {ok, assigned, blocked} (no internal details)
```

Why two PHP files instead of one:
- `app/` is already denied to HTTP by `app/web.config`. Anything placed there
  cannot be called from the internet even if a bug exists in it. Only the thin
  entry point in `main/api/` is reachable, and its only job is to check the
  request and then `require` the engine. This is the same separation the
  project already uses between pages in `main/php/` and actions in `app/actions/`.
- The engine has no knowledge of HTTP, so it can also be run from the command
  line for testing (`php app/includes/pitch_engine.php --dry-run`) without
  faking requests.

Why the entry point must NOT use `bootstrap.php`:
`bootstrap.php` requires a logged-in session and redirects to `login.php`.
Apps Script has no session. The endpoint therefore needs its own
authentication (HMAC, Phase 3), exactly as `login.php` and
`move_to_usciti.php` already opt out of bootstrap for their own reasons.

---

## Phase 0 — Decisions and inputs (before any code)

| # | Question | Why it matters |
|---|----------|----------------|
| 0.1 | Assignment conditions (length, power, pitch zones, nationality, stay length, ...) | Drives the `piazzole` table columns and the scoring function. |
| 0.2 | Tie-break between several valid pitches | Recommended default: **best fit** — the smallest pitch that fits. A greedy heuristic from bin-packing: it keeps large pitches free for large vehicles. |
| 0.3 | Processing order of unassigned reservations | Recommended: `Arrival DateTime` ascending, then `Timestamp` (first come, first served). Order changes outcomes with greedy algorithms. |
| 0.4 | What "date is full" means | Option A: zero free pitches for the night. Option B: per length (no free pitch ≥ L) → use `lengthRestrictions`. Clarify what `lengthRestrictions.length` means in the public form: "exactly L" or "L and above". |
| 0.5 | Can the automation ever change a pitch already set by a human? | Recommended: **never**. It only fills `Piazzola IS NULL`. |
| 0.6 | Horizon of dates to evaluate | e.g. today → +365 days. Must not exceed the `max 365` limits already enforced in `bUI.php::validatePayload`. |
| 0.7 | Is there a CLI scheduler on the host (Windows Task Scheduler)? | If yes, running `php.exe` locally is safer than any HTTP webhook (nothing exposed). Apps Script is the fallback when hosting allows no scheduled tasks. |
| 0.8 | How do reservations reach `prenotazioni` today (the Gmail Apps Script)? | The existing endpoint's authentication should be reviewed and aligned with Phase 3. That code is not in this repository. |

Deliverable: a short written rule list, e.g.
`pitch.max_length >= res.Lunghezza AND (res.Corrente IS NULL OR pitch.has_power)`.

---

## Phase 1 — Data model

Today pitches exist only as the number range `1–49` hard-coded in several
files. Rules need properties per pitch, so they need a table.

```sql
-- Master data: one row per physical pitch
CREATE TABLE `piazzole` (
  `numero`       TINYINT UNSIGNED NOT NULL,          -- 1–49, same value as `Piazzola`
  `max_length`   DECIMAL(3,1)     NOT NULL,          -- metres
  `has_power`    TINYINT(1)       NOT NULL DEFAULT 1,
  `zone`         VARCHAR(20)      DEFAULT NULL,
  `auto_enabled` TINYINT(1)       NOT NULL DEFAULT 1, -- 0 = never auto-assign (e.g. reserved, broken)
  `priority`     SMALLINT         NOT NULL DEFAULT 0, -- tie-break, lower first
  PRIMARY KEY (`numero`)
);

-- Audit trail: who/what assigned which pitch, and when
CREATE TABLE `auto_assign_log` (
  `id`                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `run_id`            CHAR(36)      NOT NULL,          -- the nonce of the run
  `registration_code` VARCHAR(50)   NOT NULL,
  `piazzola`          TINYINT UNSIGNED DEFAULT NULL,   -- NULL = no pitch found
  `reason`            VARCHAR(255)  NOT NULL,          -- e.g. 'best-fit 6.0m', 'no pitch >= 7.4m'
  `created_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_run` (`run_id`)
);

-- Replay protection: every accepted request id is stored once
CREATE TABLE `auto_assign_nonce` (
  `nonce`       CHAR(36) NOT NULL,
  `received_at` DATETIME NOT NULL,
  PRIMARY KEY (`nonce`)                              -- PRIMARY KEY makes a reused nonce fail on INSERT
);

-- Dates this automation blocked (so it only ever un-blocks its own dates)
CREATE TABLE `auto_blocked_dates` (
  `blocked_date` DATE           NOT NULL,
  `kind`         VARCHAR(20)    NOT NULL,            -- 'arrival' | 'length'
  `length`       VARCHAR(4)     NOT NULL DEFAULT '', -- '' for kind=arrival
  PRIMARY KEY (`blocked_date`, `kind`, `length`)
);
```

Why `auto_blocked_dates` is essential: `config2.json` mixes dates blocked by
hand in `bUI.php` with dates the automation will add. Without a record of
which dates are "ours", the automation could not tell, when capacity frees up,
whether a date may be re-opened — and it would silently re-open a date a human
closed on purpose (holidays, maintenance).

Also: append the new tables to `schema.sql` so the schema file
stays the single reference.

---

## Phase 2 — Core engine (`app/includes/pitch_engine.php`)

Pure logic: input = DB rows, output = list of decisions. No HTTP, no output.

### 2.1 Occupancy: the overlap rule

Two stays on the same pitch conflict when their time intervals overlap. Treat
each stay as a half-open interval `[arrival, departure)`. Then:

```
A overlaps B  ⇔  A.arrival < B.departure  AND  B.arrival < A.departure
```

Half-open means a guest leaving at 10:00 and another arriving at 14:00 the same
day do not conflict — which matches a campsite turnover.

All four tables occupy pitches, so all four must be read, mirroring
`mappa.php`:

```sql
SELECT `Piazzola`, `Arrival DateTime` AS a, `Departure DateTime` AS d FROM registrati   WHERE `Active`='Y' AND `Piazzola` IS NOT NULL
UNION ALL
SELECT `Piazzola`, `Arrival DateTime`, `Departure DateTime`          FROM prenotazioni WHERE `Active`='Y' AND `Piazzola` IS NOT NULL
UNION ALL
SELECT `Piazzola`, `Arrival DateTime`, `Departure DateTime`          FROM stanziali    WHERE `Active`='Y' AND `Piazzola` IS NOT NULL
UNION ALL
SELECT `Piazzola`, `Arrival DateTime`, `Departure DateTime`          FROM rimessaggi   WHERE `Active`='Y' AND `Piazzola` IS NOT NULL;
```

Edge cases to decide and code explicitly:
- `stanziali` / `rimessaggi` with `Departure DateTime` NULL → treat as
  occupied forever (`9999-12-31`).
- `mappa.php` moves past `Arrival DateTime` of `prenotazioni` to `NOW()+5min`
  (no-shows keep their pitch). The engine reads the same rows, so a no-show
  keeps blocking its pitch until a human deletes it. Intended, but be aware.
- Rows with NULL arrival or departure in `prenotazioni` → skip and log, never guess.

### 2.2 Assignment loop

```
lock (see 2.4)
BEGIN TRANSACTION
  unassigned = SELECT ... FROM prenotazioni
               WHERE Active='Y' AND Piazzola IS NULL
               ORDER BY `Arrival DateTime`, `Timestamp`
               FOR UPDATE                       -- row lock: a human edit waits
  for each r in unassigned:
      candidates = pitches where auto_enabled = 1
                         AND rules(r, pitch)            -- Phase 0 conditions
                         AND no overlap with occupancy
      if candidates empty: log 'no pitch'; continue
      p = best_fit(candidates)                  -- smallest max_length, then priority
      UPDATE prenotazioni SET Piazzola = p
        WHERE id_prenotazione = r.id AND Piazzola IS NULL   -- guard
      add (p, r.arrival, r.departure) to in-memory occupancy  -- so the next r sees it
      log decision
COMMIT
```

Key ideas:
- The in-memory occupancy update is what stops two reservations in the same
  run from getting the same pitch.
- `AND Piazzola IS NULL` in the `UPDATE` is a second guard: if a human set a
  pitch a moment earlier, the update affects 0 rows and the engine does not
  overwrite it. Check `rowCount()`.
- Transaction: either the whole run is saved or none of it.

### 2.3 Capacity per date

For each night `D` in the horizon:
`occupied(D)` = stays with `arrival < D+1 00:00` and `departure > D 00:00`
(adapt to your check-in/check-out hours).
`free(D)` = auto-assignable pitches not occupied on `D`, filtered per length
if Phase 0.4 chose Option B.

Output: the set of dates (and lengths) that must be blocked.

### 2.4 One run at a time

If a run takes longer than expected and the next trigger fires, two runs would
assign concurrently. Use a MySQL advisory lock:

```php
$got = $pdo->query("SELECT GET_LOCK('auto_assign', 0)")->fetchColumn();
if ((int)$got !== 1) { /* another run is active: exit quietly */ }
// ... work ...
$pdo->query("SELECT RELEASE_LOCK('auto_assign')");
```

`GET_LOCK` is released automatically if the PHP process dies, unlike a lock
file that can be left behind.

### 2.5 Dry-run mode

A flag (`AUTOASSIGN_DRY_RUN=1`) that runs everything, logs every decision, but
rolls back the transaction and skips the JSON write. Run in this mode for
several days in production before switching it off.

---

## Phase 3 — Entry point and security (`main/api/auto_assign.php`)

Threat model: the URL is public. Anyone who finds it can call it. The goal is
that only your Apps Script can make it do anything, that a captured request
cannot be reused, and that a successful attacker could at worst trigger an
extra idempotent run.

### 3.1 Checklist

| # | Control | How | Why |
|---|---------|-----|-----|
| S1 | HTTPS only | Reject if `$_SERVER['HTTPS']` is not `on`; IIS HTTP→HTTPS redirect | Secret and data never travel in clear text. |
| S2 | POST only | 405 for other methods; restrict verbs in `main/api/web.config` | Prevents crawlers/prefetchers triggering it via GET. |
| S3 | Body size limit | Reject > 1 KB | The body is tiny; large bodies are abuse. Same idea as the 256 KB cap in `bUI.php`. |
| S4 | HMAC-SHA256 signature | Header `X-Signature: hex(hmac(body, secret))`, verify with `hash_equals` | Proves the sender knows the secret without ever sending it; any change to the body breaks the signature. |
| S5 | Timestamp window | `abs(time() - body.ts) <= 300` | A captured request expires after 5 minutes. |
| S6 | Nonce (one-time id) | `INSERT` into `auto_assign_nonce`; duplicate key → reject; purge rows > 1 day | A captured request cannot be replayed even inside the 5-minute window. |
| S7 | Secret storage | Server: new `automation.env` next to `db.env` in `GESTIONALE_ROOT` (outside web root). Apps Script: Script Properties, never in code | Code gets shared and committed; env/properties do not. `.gitignore` already excludes `.env`. |
| S8 | Secret strength and rotation | 32 random bytes (`bin2hex(random_bytes(32))`); rotate if leaked | Brute force becomes infeasible. |
| S9 | No input controls behaviour | The engine ignores everything in the body except `ts`/`nonce` | Nothing to inject: no dates, ids or SQL fragments come from outside. |
| S10 | Kill switch | `AUTOASSIGN_ENABLED=0` in `automation.env` → return 503 | Stops automation instantly without touching code or Google. |
| S11 | Least-privilege DB user (if hosting allows) | Separate MySQL user: SELECT on the 4 tables + `piazzole`, UPDATE(`Piazzola`) on `prenotazioni`, INSERT on log/nonce tables | If the endpoint is ever compromised, it cannot delete or read beyond what it needs. |
| S12 | Generic errors | Return `{ok:false}` + HTTP code; details only in `error_log` | Same pattern as `jsonError()` in `move_to_usciti.php`; error text helps attackers. |
| S13 | Security headers | Copy the header block from `bootstrap.php` (CSP, nosniff, no-store) | Consistent hardening even for a JSON endpoint. |
| S14 | Rate limit | Reject if the last accepted run was < 60 s ago (read from log table) | Even with the secret, the endpoint cannot be hammered. |
| S15 | Audit | Every run and decision written to `auto_assign_log` | Lets you answer "why is this guest on pitch 12?" |

Why not an IP allowlist: Apps Script requests come from a large, changing
range of Google addresses, so an allowlist would be both fragile and weak.

### 3.2 Signature verification (sketch)

```php
$raw = file_get_contents('php://input', false, null, 0, 1025);
if ($raw === false || strlen($raw) > 1024) { fail(413); }

$sig      = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
$expected = hash_hmac('sha256', $raw, $secret);
if (!is_string($sig) || !hash_equals($expected, $sig)) { fail(401); }
// hash_equals compares in constant time: a normal == would leak, through
// response timing, how many leading characters were correct.

$body = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
if (abs(time() - (int)$body['ts']) > 300) { fail(401); }
// then INSERT the nonce; a duplicate-key exception => fail(409)
```

Order matters: verify the signature before parsing JSON or touching the DB, so
unauthenticated traffic costs almost nothing and reaches no logic.

---

## Phase 4 — Writing `config2.json` safely (`app/includes/config_store.php`)

### 4.1 Problems with the current write path

- `bUI.php` writes with `file_put_contents(..., LOCK_EX)`. The lock only stops
  two writers at the same moment; a reader (the public form) can still read a
  half-written file, and nothing stops a "read-modify-write" race.
- `bUI.php` saves the whole document the operator loaded in the browser. If the
  automation adds a date while the operator has the page open, the operator's
  save overwrites it. With a 15-minute trigger this self-heals at the next run,
  because the engine recomputes from scratch each time (idempotent).
- The path is hard-coded in `bUI.php`. Move it to `automation.env` (or a shared
  constant) so both writers use the same path.

### 4.2 Safe merge procedure

```
open lock file config2.json.lock, flock(LOCK_EX)     -- serialises writers
read config2.json, json_decode
ours_old = SELECT FROM auto_blocked_dates
ours_new = dates computed in Phase 2.3
arrivalDisabledDates = (current − (ours_old − ours_new)) ∪ ours_new
                       -- remove only dates we added and no longer need,
                       -- never remove a manual date
validate with the same rules as bUI.php::validatePayload  (extract it into
                       config_store.php and require it from both files)
write to config2.json.tmp, then rename() over config2.json   -- atomic swap
replace auto_blocked_dates with ours_new
release lock
```

Why temp file + rename: readers see either the old complete file or the new
complete file, never a truncated one.

Then change `bUI.php` to use the same `config_store.php` lock, so the two
writers never interleave.

### 4.3 Known limitation: multi-night stays

Blocking an arrival date only stops arrivals on that day. A guest arriving the
day before a full date for three nights would still be accepted by the form.
Two options:
- block every arrival date `X` for which some night in `[X, X+min_stay)` is
  full (over-blocks), or
- add a server-side capacity check in the public reservation endpoint (correct
  fix; requires changes to the reservations app).

Same for the 15-minute delay: two bookings in the same window can both take
the last pitch. The engine will log "no pitch" for the second; decide whether
that triggers an email to staff (recommended) or a refusal.

---

## Phase 5 — Apps Script trigger

```javascript
// Script Properties (Project Settings → Script Properties):
//   AUTOASSIGN_URL    = https://<domain>/.../main/api/auto_assign.php
//   AUTOASSIGN_SECRET = <64 hex chars, same as automation.env>

function runAutoAssign() {
  const props  = PropertiesService.getScriptProperties();
  const body   = JSON.stringify({
    ts:    Math.floor(Date.now() / 1000),
    nonce: Utilities.getUuid(),
  });
  const raw = Utilities.computeHmacSha256Signature(body, props.getProperty('AUTOASSIGN_SECRET'));
  const sig = raw.map(b => ('0' + (b & 0xff).toString(16)).slice(-2)).join('');
  // computeHmacSha256Signature returns signed bytes (-128..127); "& 0xff"
  // turns them into 0..255 so the hex matches PHP's hash_hmac output.

  const res = UrlFetchApp.fetch(props.getProperty('AUTOASSIGN_URL'), {
    method: 'post',
    contentType: 'application/json',
    payload: body,
    headers: { 'X-Signature': sig },
    muteHttpExceptions: true,   // so we can read the status code instead of throwing
  });
  if (res.getResponseCode() !== 200) {
    console.error('auto_assign failed: ' + res.getResponseCode());  // never log the secret
  }
}

// Run once by hand to install the trigger.
function installTrigger() {
  ScriptApp.newTrigger('runAutoAssign').timeBased().everyMinutes(15).create();
}
```

Quota check (consumer Google account, verify current values at
https://developers.google.com/apps-script/guides/services/quotas):
- 15 min → 96 runs/day.
- URL Fetch calls: limit 20,000/day → 96 is under 1 %.
- Triggers total runtime: limit 90 min/day. At ~2–3 s per run ≈ 5 min/day.
- Conclusion: 15 minutes is far from the limit. The interval is a business
  choice (staleness of `config2.json`) rather than a quota constraint;
  `everyMinutes` accepts 1, 5, 10, 15 or 30.

Use a separate Apps Script project from the Gmail one, so a failure or quota
problem in one does not stop the other, and each has its own secret.

---

## Phase 6 — Testing

1. Unit-level (CLI, no DB): feed the overlap function hand-written intervals —
   same-day turnover, touching intervals, nested stays, NULL departure.
2. Engine against a copy of the DB (`mysqldump` → local MySQL), dry-run:
   compare decisions with what staff would have chosen.
3. Endpoint security tests with `curl`:
   - no signature → 401; wrong signature → 401
   - valid request replayed → 409
   - `ts` 10 minutes old → 401
   - GET → 405; 2 KB body → 413
   - `AUTOASSIGN_ENABLED=0` → 503
4. Concurrency: run two requests at once → second one exits on `GET_LOCK`.
5. JSON: add a manual date in `bUI.php`, let the engine run, confirm the manual
   date survives; free a date, confirm only auto dates are removed.

---

## Phase 7 — Rollout

1. Deploy tables + engine, `AUTOASSIGN_DRY_RUN=1`, trigger active. Observe
   `auto_assign_log` for a week.
2. Enable assignment, keep the JSON write disabled (separate flag
   `AUTOASSIGN_WRITE_CONFIG=0`).
3. Enable the JSON write.
4. Small admin view (optional): last run time, last N decisions, "no pitch"
   list — read from `auto_assign_log`, behind `bootstrap.php`.
5. Alert: if no successful run in 1 hour, or any "no pitch" decision, send an
   email (Apps Script `MailApp` can do this from the response JSON).

---

## Proposed file layout

```
app/includes/pitch_engine.php      # Phase 2 — logic only
app/includes/config_store.php      # Phase 4 — locked JSON read/merge/write + shared validation
main/api/auto_assign.php           # Phase 3 — public, thin, authenticated entry point
main/api/web.config                # POST only, no directory browsing
<GESTIONALE_ROOT>/automation.env   # secret, flags, config2.json path (not in git)
schema.sql             # + piazzole, auto_assign_log, auto_assign_nonce, auto_blocked_dates
docs/apps_script/auto_assign.gs    # copy of the Apps Script code for reference (no secret)
```

## Order of work

0 → 1 → 2 (with CLI dry-run) → 3 → 5 (dry-run end-to-end) → 4 → 6 → 7.
Phase 4 comes after 5 on purpose: the riskiest write (the public form's
config) is switched on only after assignment has been proven in production.
